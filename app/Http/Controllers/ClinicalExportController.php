<?php

namespace App\Http\Controllers;

use App\Models\ClinicalExport;
use App\Models\Study;
use App\Models\Subject;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\DataManagement\ClinicalExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClinicalExportController extends Controller
{
    public function storeStudy(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        ClinicalExportService $exports,
    ): JsonResponse|RedirectResponse {
        $access->assertStudy($request->user(), $study, 'export.manage');
        $export = $exports->requestStudy($study, $request->user(), $request)->fresh();

        return $request->expectsJson()
            ? response()->json($export, 202)
            : back()->with('status', 'Eksport badania został dodany do kolejki.');
    }

    public function storeCertifiedCopy(
        Request $request,
        Subject $subject,
        ClinicalAccessService $access,
        ClinicalExportService $exports,
    ): JsonResponse|RedirectResponse {
        $access->assertSubject($request->user(), $subject, 'data.read');
        $export = $exports->requestCertifiedCopy($subject, $request->user(), $request)->fresh();

        return $request->expectsJson()
            ? response()->json($export, 202)
            : back()->with('status', 'Poświadczona kopia danych uczestnika została dodana do kolejki.');
    }

    public function download(
        Request $request,
        ClinicalExport $clinicalExport,
        ClinicalAccessService $access,
        ClinicalExportService $exports,
        AuditTrailService $audit,
    ): StreamedResponse {
        $clinicalExport->loadMissing(['study.tenant', 'subject']);
        abort_if(
            $clinicalExport->export_type === 'privacy_rights_export',
            403,
            'Eksport praw osoby nie jest dostępny przez zwykłe uprawnienie data.read; wymaga kontrolowanego workflow prywatności.',
        );
        if ($clinicalExport->subject) {
            $access->assertSubject($request->user(), $clinicalExport->subject, 'data.read');
        } else {
            $access->assertStudy($request->user(), $clinicalExport->study, 'export.manage');
        }
        $exports->assertAccessAllowed($clinicalExport);

        abort_unless($clinicalExport->status === 'completed' && $clinicalExport->artifact_path, 409, 'Eksport nie jest jeszcze gotowy.');
        abort_if($clinicalExport->expires_at?->isPast(), 410, 'Okres dostępności eksportu wygasł.');
        abort_unless(Storage::disk($clinicalExport->artifact_disk)->exists($clinicalExport->artifact_path), 404);

        $audit->record(
            $clinicalExport->study->tenant,
            $clinicalExport->study,
            $request->user(),
            'clinical_export.downloaded',
            $clinicalExport,
            ['export_uuid' => $clinicalExport->uuid, 'artifact_sha256' => $clinicalExport->artifact_sha256],
            'Authorized controlled export download',
            $request,
        );

        return Storage::disk($clinicalExport->artifact_disk)->download(
            $clinicalExport->artifact_path,
            $clinicalExport->export_type.'-'.$clinicalExport->uuid.'.zip',
            ['Content-Type' => 'application/zip', 'X-Content-SHA256' => $clinicalExport->artifact_sha256],
        );
    }
}
