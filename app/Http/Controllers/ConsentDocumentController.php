<?php

namespace App\Http\Controllers;

use App\Models\ConsentDocument;
use App\Models\Study;
use App\Models\StudySite;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\StudyConfigurationGate;
use App\Support\ClinicTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ConsentDocumentController extends Controller
{
    public function store(Request $request, Study $study, ClinicalAccessService $access, AuditTrailService $audit): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'form.manage');
        abort_unless(
            in_array($study->status->value, ['draft', 'startup', 'recruiting', 'active', 'suspended'], true),
            422,
            'Nową wersję zgody można rejestrować tylko przed zablokowaniem bazy i archiwizacją badania.',
        );
        $data = $request->validate([
            'consent_type' => ['required', 'alpha_dash:ascii', 'max:80'],
            'version' => ['required', 'string', 'max:80', Rule::unique('consent_documents')->where('study_id', $study->id)->where('consent_type', $request->input('consent_type'))],
            'title' => ['required', 'string', 'max:255'],
            'document_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/i'],
            'study_site_id' => ['nullable', 'integer', Rule::exists('study_sites', 'id')->where('study_id', $study->id)],
            'country_code' => ['nullable', 'string', 'size:2'],
            'language_code' => ['required', 'regex:/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?$/', 'max:12'],
            'supersedes_consent_document_id' => ['nullable', 'integer'],
            'requires_reconsent' => ['nullable', 'boolean'],
            'effective_from' => ['nullable', 'date'],
        ]);

        $site = isset($data['study_site_id']) ? StudySite::query()->findOrFail($data['study_site_id']) : null;
        $data = ClinicTime::normalize($data, ['effective_from'], ClinicTime::zoneFor($request, $site));
        if ($site && isset($data['country_code']) && strtoupper($data['country_code']) !== strtoupper($site->country_code)) {
            throw ValidationException::withMessages(['country_code' => 'Kraj dokumentu musi odpowiadać krajowi ośrodka.']);
        }
        if (isset($data['supersedes_consent_document_id'])) {
            ConsentDocument::query()
                ->where('study_id', $study->id)
                ->where('consent_type', $data['consent_type'])
                ->findOrFail($data['supersedes_consent_document_id']);
        }
        $data['country_code'] = strtoupper($data['country_code'] ?? $site?->country_code ?? '') ?: null;
        $data['language_code'] = strtolower($data['language_code']);

        DB::transaction(function () use ($request, $study, $audit, $data): void {
            $document = $study->consentDocuments()->create([
                ...$data,
                'uuid' => (string) Str::uuid(),
                'document_sha256' => strtolower($data['document_sha256']),
                'requires_reconsent' => $request->boolean('requires_reconsent'),
                'status' => 'draft',
                'created_by' => $request->user()->id,
            ]);
            $study->loadMissing('tenant');
            $audit->record($study->tenant, $study, $request->user(), 'consent_document.created', $document, [
                'consent_type' => $document->consent_type,
                'version' => $document->version,
                'document_sha256' => $document->document_sha256,
            ], 'Consent document registered for independent approval', $request);
        }, 3);

        return back()->with('status', 'Wersja dokumentu zgody została zarejestrowana.');
    }

    public function approve(Request $request, ConsentDocument $document, ClinicalAccessService $access, AuditTrailService $audit, StudyConfigurationGate $configuration): RedirectResponse
    {
        $document->loadMissing('study.tenant');
        $access->assertStudy($request->user(), $document->study, 'form.manage');
        if (config('clinic.release.require_independent_approval') && $document->created_by === $request->user()->id) {
            throw ValidationException::withMessages(['approval' => 'Dokument zgody zatwierdza niezależna druga osoba.']);
        }

        DB::transaction(function () use ($request, $document, $audit, $configuration): void {
            $configuration->assertOpen($document->study);
            $locked = ConsentDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'draft' && $locked->approved_at === null, 422, 'Dokument nie oczekuje na zatwierdzenie.');
            $effectiveFrom = $locked->effective_from ?? now();
            $current = ConsentDocument::query()
                ->where('study_id', $locked->study_id)
                ->where('consent_type', $locked->consent_type)
                ->where('language_code', $locked->language_code)
                ->where('status', 'approved')
                ->whereNull('effective_to')
                ->where(fn ($query) => $locked->study_site_id === null
                    ? $query->whereNull('study_site_id')
                    : $query->where('study_site_id', $locked->study_site_id))
                ->where(fn ($query) => $locked->country_code === null
                    ? $query->whereNull('country_code')
                    : $query->where('country_code', $locked->country_code))
                ->lockForUpdate()
                ->first();
            if ($current && $locked->supersedes_consent_document_id !== $current->id) {
                throw ValidationException::withMessages([
                    'supersedes_consent_document_id' => 'Nowa obowiązująca wersja musi jawnie wskazać zastępowany dokument.',
                ]);
            }
            if ($current) {
                $current->update(['status' => 'retired', 'effective_to' => $effectiveFrom]);
            }
            $locked->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'effective_from' => $effectiveFrom,
            ]);
            $audit->record($document->study->tenant, $document->study, $request->user(), 'consent_document.approved', $locked, [
                'consent_type' => $locked->consent_type,
                'version' => $locked->version,
                'document_sha256' => $locked->document_sha256,
                'country_code' => $locked->country_code,
                'study_site_id' => $locked->study_site_id,
                'language_code' => $locked->language_code,
                'supersedes_document_uuid' => $current?->uuid,
            ], 'Independent approval of consent document', $request);
        }, 3);

        return back()->with('status', 'Dokument zgody został zatwierdzony.');
    }
}
