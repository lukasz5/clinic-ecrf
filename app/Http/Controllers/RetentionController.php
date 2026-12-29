<?php

namespace App\Http\Controllers;

use App\Models\ArchiveCheckpoint;
use App\Models\ClinicalExport;
use App\Models\LegalHold;
use App\Models\RecordRetentionPolicy;
use App\Models\Study;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\StudyArchivalOverview;
use App\Services\DataManagement\RecordRetentionService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class RetentionController extends Controller
{
    public function index(Request $request, Study $study, ClinicalAccessService $access, StudyArchivalOverview $overview): View
    {
        $access->assertStudy($request->user(), $study, 'audit.read');

        return view('studies.retention', [
            'study' => $study,
            'canManage' => $access->allowsStudy($request->user(), $study, 'study.manage'),
            'canExport' => $access->allowsStudy($request->user(), $study, 'export.manage'),
            ...$overview->build($study),
            'policies' => RecordRetentionPolicy::query()->where('study_id', $study->id)->with('creator')->orderBy('record_class')->get(),
            'holds' => LegalHold::query()->where('study_id', $study->id)->with('subject')->latest('placed_at')->get(),
            'exports' => ClinicalExport::query()->where('study_id', $study->id)->where('status', 'completed')->doesntHave('archiveCheckpoint')->latest('id')->get(),
            'checkpoints' => ArchiveCheckpoint::query()->where('study_id', $study->id)->with('clinicalExport', 'creator', 'verifier')->latest('id')->get(),
        ]);
    }

    public function storePolicy(Request $request, Study $study, ClinicalAccessService $access, RecordRetentionService $service): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'study.manage');
        $validated = $request->validate([
            'record_class' => ['required', Rule::in(['clinical_data_archive', 'audit_evidence', 'essential_documents', 'integration_evidence', 'safety_records'])],
            'retention_years' => ['required', 'integer', 'min:1', 'max:50'],
            'disposition_action' => ['required', Rule::in(['review_then_destroy', 'permanent_archive'])],
            'worm_required' => ['required', 'boolean'],
        ]);
        $service->createPolicy($study, $validated, $request->user(), $request);

        return back()->with('status', 'Okres przechowywania zapisano. Teraz zatwierdza go druga osoba.');
    }

    public function approvePolicy(Request $request, RecordRetentionPolicy $policy, ClinicalAccessService $access, RecordRetentionService $service): RedirectResponse
    {
        $policy->loadMissing('study');
        $access->assertStudy($request->user(), $policy->study, 'study.manage');
        $validated = $request->validate(['password' => ['required', 'string']]);
        $service->approvePolicy($policy, $request->user(), $validated['password'], $request);

        return back()->with('status', 'Okres przechowywania został zatwierdzony.');
    }

    public function placeHold(Request $request, Study $study, ClinicalAccessService $access, RecordRetentionService $service): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'export.manage');
        $validated = $request->validate([
            'scope_type' => ['required', Rule::in(['study', 'subject', 'entity'])],
            'scope_id' => ['nullable', 'required_unless:scope_type,study', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:10', 'max:4000'],
        ]);
        $service->placeHold($study, $validated, $request->user(), $request);

        return back()->with('status', 'Blokada została włączona. Wskazane dane nie mogą zostać usunięte.');
    }

    public function releaseHold(Request $request, LegalHold $hold, ClinicalAccessService $access, RecordRetentionService $service): RedirectResponse
    {
        $hold->loadMissing('study');
        $access->assertStudy($request->user(), $hold->study, 'export.manage');
        $validated = $request->validate(['password' => ['required', 'string'], 'reason' => ['required', 'string', 'min:10', 'max:4000']]);
        $service->releaseHold($hold, $request->user(), $validated['password'], $validated['reason'], $request);

        return back()->with('status', 'Blokada usunięcia danych została zwolniona.');
    }

    public function stageArchive(Request $request, Study $study, ClinicalAccessService $access, RecordRetentionService $service): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'export.manage');
        $validated = $request->validate(['clinical_export_id' => ['required', 'integer']]);
        $export = ClinicalExport::query()->where('study_id', $study->id)->findOrFail($validated['clinical_export_id']);
        $service->stageArchive($export, $request->user(), $request);

        return back()->with('status', 'Kopię zapisano w archiwum, a jej suma kontrolna się zgadza. Teraz druga osoba potwierdza, że kopii nie można zmienić.');
    }

    public function recordWormEvidence(Request $request, ArchiveCheckpoint $checkpoint, ClinicalAccessService $access, RecordRetentionService $service): RedirectResponse
    {
        $checkpoint->loadMissing('study');
        $access->assertStudy($request->user(), $checkpoint->study, 'export.manage');
        $validated = $this->validatedReceipt($request, [
            'provider_signature' => ['required', 'string', 'max:1000'],
            'password' => ['required', 'string'],
        ]);
        $validated['provider_signature'] = preg_replace('/\s+/', '', $validated['provider_signature']);
        $service->recordWormEvidence($checkpoint, $validated, $request->user(), $request);

        return back()->with('status', 'Potwierdzono, że kopii w archiwum nie można zmienić.');
    }

    /** The file to be signed by the archive, built from the same data as the confirmation. */
    public function receiptDocument(Request $request, ArchiveCheckpoint $checkpoint, ClinicalAccessService $access, RecordRetentionService $service): Response
    {
        $checkpoint->loadMissing('study');
        $access->assertStudy($request->user(), $checkpoint->study, 'export.manage');
        $document = $service->receiptDocument($checkpoint, $this->validatedReceipt($request));

        return response($document, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="potwierdzenie-archiwum-'.$checkpoint->uuid.'.json"',
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function validatedReceipt(Request $request, array $extra = []): array
    {
        $validated = $request->validate([
            'worm_provider' => ['required', 'string', 'max:120'],
            'object_version_id' => ['required', 'string', 'max:500'],
            'provider_receipt_id' => ['required', 'string', 'max:500'],
            'object_lock_mode' => ['required', Rule::in(['COMPLIANCE'])],
            'retention_until' => ['required', 'date', 'after:today'],
            ...$extra,
        ]);
        $validated['retention_until'] = Carbon::parse($validated['retention_until'])->endOfDay();

        return $validated;
    }
}
