<?php

namespace App\Services\DataManagement;

use App\Enums\StudyStatus;
use App\Enums\SubjectProcessingPurpose;
use App\Jobs\BuildClinicalExport;
use App\Models\ClinicalExport;
use App\Models\PrivacyPolicyRelease;
use App\Models\PrivacyRequest;
use App\Models\Study;
use App\Models\StudyCloseoutSnapshot;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Privacy\PrivacyDiscoveryService;
use App\Services\Privacy\PrivacyHostOutboxService;
use App\Services\Privacy\PrivacyPolicyService;
use App\Services\Privacy\PrivacyProcessingGuard;
use App\Services\Privacy\PrivacyRequestEventService;
use App\Support\Branding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

class ClinicalExportService
{
    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly ClinicalExportSnapshotBuilder $snapshotBuilder,
        private readonly CdiscOdmExportService $odm,
        private readonly ClinicalReconstructionPackageService $reconstruction,
        private readonly PrivacyPolicyService $privacyPolicies,
        private readonly PrivacyDiscoveryService $privacyDiscovery,
        private readonly PrivacyRequestEventService $privacyEvents,
        private readonly PrivacyHostOutboxService $privacyOutbox,
        private readonly PrivacyProcessingGuard $privacyProcessing,
    ) {}

    public function requestStudy(Study $study, User $requester, Request $request): ClinicalExport
    {
        $this->privacyProcessing->assertStudySubjectProcessingAllowed(
            $study,
            SubjectProcessingPurpose::ClinicalExport,
        );

        return $this->request($study, null, 'study_export', $requester, $request, $this->standardPrivacyBinding($study));
    }

    public function requestCertifiedCopy(Subject $subject, User $requester, Request $request): ClinicalExport
    {
        $subject->loadMissing('study');
        $this->privacyProcessing->assertSubjectProcessingAllowed(
            $subject,
            SubjectProcessingPurpose::ClinicalExport,
        );

        return $this->request($subject->study, $subject, 'subject_certified_copy', $requester, $request, $this->standardPrivacyBinding($subject->study));
    }

    public function requestPrivacyRightsCopy(Subject $subject, PrivacyRequest $privacyRequest, string $recipientCode): ClinicalExport
    {
        $subject->loadMissing('study');
        $this->privacyProcessing->assertSubjectProcessingAllowed(
            $subject,
            SubjectProcessingPurpose::PrivacyRights,
        );
        $privacyRequest->loadMissing('policy');
        $recordClass = (string) config('clinic.privacy.rights_record_class', 'data_subject_rights');
        $this->privacyPolicies->assertAllows(
            $privacyRequest->policy,
            $privacyRequest->purpose_code,
            $recordClass,
            $recipientCode,
        );

        return $this->request($subject->study, $subject, 'privacy_rights_export', null, null, [
            'policy' => $privacyRequest->policy,
            'privacy_request_id' => $privacyRequest->id,
            'purpose_code' => $privacyRequest->purpose_code,
            'recipient_code' => $recipientCode,
            'record_class' => $recordClass,
            'transfer_code' => null,
        ], false);
    }

    public function dispatch(ClinicalExport $export): void
    {
        BuildClinicalExport::dispatch($export->id)->afterCommit();
    }

    public function build(ClinicalExport $export): ClinicalExport
    {
        $export->loadMissing(['study.tenant', 'subject', 'requester', 'privacyPolicy', 'privacyRequest']);
        $this->assertAccessAllowed($export);
        $export->update(['status' => 'running', 'started_at' => now(), 'failure_message' => null]);

        $snapshot = $this->snapshotBuilder->build($export);
        $reconstructionPackage = $this->reconstruction->buildFromClinicalData($snapshot['clinical_data']);
        $archiveLifecycle = $this->archiveLifecycleBinding($export);
        $files = [
            'clinical-data.json' => $this->json($snapshot['clinical_data']),
            'clinical-data.csv' => $this->snapshotBuilder->toCsv($snapshot['clinical_data']),
            'clinical-data.cdisc-odm-1.3.2.xml' => $this->odm->toXml($snapshot['clinical_data']),
            'clinical-reconstruction.v2.json' => $this->json($reconstructionPackage),
            'certified-copy.html' => $this->snapshotBuilder->toHtml($snapshot['clinical_data'], $snapshot['counts']),
            'offline-viewer.html' => $this->snapshotBuilder->toHtml($snapshot['clinical_data'], $snapshot['counts']),
            'audit-events.json' => $this->json($snapshot['audit_events']),
            'signatures.json' => $this->json($snapshot['signatures']),
            'queries.json' => $this->json($snapshot['queries']),
            'tenant-audit-hash-index.csv' => $this->snapshotBuilder->auditHashIndexCsv($snapshot['audit_hash_index']),
            'README.txt' => $this->readme($export),
        ];
        if ($export->export_type === 'privacy_rights_export' && $export->subject) {
            $files['privacy-rights-discovery.json'] = $this->json($this->privacyDiscovery->forSubject($export->subject));
        }

        $fileManifest = [];
        foreach ($files as $name => $contents) {
            $fileManifest[$name] = [
                'sha256' => hash('sha256', $contents),
                'bytes' => strlen($contents),
            ];
        }

        $manifest = [
            'manifest_version' => 'clinic-certified-copy.v1',
            'export_uuid' => $export->uuid,
            'export_type' => $export->export_type,
            'generated_at_utc' => now('UTC')->toIso8601String(),
            'study_uuid' => $export->study->uuid,
            'subject_uuid' => $export->subject?->uuid,
            'subject_key' => $export->subject?->subject_key,
            'cutoff_audit_event_id' => $snapshot['cutoff_audit_event_id'],
            'tenant_chain_cutoff_hash' => $snapshot['tenant_chain_cutoff_hash'],
            'audit_event_scope' => $snapshot['audit_event_scope'],
            'audit_hash_index_scope' => $snapshot['audit_hash_index_scope'],
            'record_counts' => $snapshot['counts'],
            'archive_lifecycle' => $archiveLifecycle,
            'privacy_binding' => $export->privacyPolicy ? [
                'contract_version' => 'clinic-privacy-ops.v1',
                'policy_uuid' => $export->privacyPolicy->uuid,
                'policy_version' => $export->privacyPolicy->version,
                'policy_definition_sha256' => $export->privacy_policy_snapshot_sha256,
                'purpose_code' => $export->purpose_code,
                'recipient_code' => $export->recipient_code,
                'record_class' => $export->privacy_record_class,
                'transfer_code' => $export->privacy_transfer_code,
                'privacy_request_uuid' => $export->privacyRequest?->uuid,
            ] : null,
            'interoperability' => [
                'cdisc_odm_xml' => '1.3.2',
                'reconstruction_contract' => ClinicalReconstructionPackageService::CONTRACT,
                'reconstruction_manifest_sha256' => $reconstructionPackage['manifest_sha256'],
                'offline_viewer_requires_application' => false,
            ],
            'direct_identifier_fields_excluded' => [
                'identity_vault_reference', 'user_email', 'ip_address', 'user_agent', 'safety_narrative',
            ],
            'files' => $fileManifest,
        ];
        $files['manifest.json'] = $this->json($manifest);

        $zipBytes = $this->zip($files);
        $disk = config('filesystems.default', 'local');
        $path = sprintf('clinical-exports/%s/%s.zip', $export->study->uuid, $export->uuid);
        if (! Storage::disk($disk)->put($path, $zipBytes)) {
            throw new RuntimeException('The private export artifact could not be stored.');
        }

        $export->update([
            'status' => 'completed',
            'completed_at' => now(),
            'expires_at' => now()->addDays(7),
            'cutoff_audit_event_id' => $snapshot['cutoff_audit_event_id'],
            'artifact_disk' => $disk,
            'artifact_path' => $path,
            'artifact_sha256' => hash('sha256', $zipBytes),
            'artifact_bytes' => strlen($zipBytes),
            'manifest' => $manifest,
            'record_counts' => $snapshot['counts'],
        ]);

        $this->audit->record(
            $export->study->tenant,
            $export->study,
            $export->requester,
            'clinical_export.completed',
            $export,
            [
                'export_uuid' => $export->uuid,
                'export_type' => $export->export_type,
                'subject_uuid' => $export->subject?->uuid,
                'artifact_sha256' => $export->artifact_sha256,
                'artifact_bytes' => $export->artifact_bytes,
                'cutoff_audit_event_id' => $export->cutoff_audit_event_id,
            ],
            'Immutable export artifact generated',
        );

        if ($export->privacyRequest) {
            DB::transaction(function () use ($export): void {
                $request = PrivacyRequest::query()->whereKey($export->privacy_request_id)->lockForUpdate()->firstOrFail();
                if (in_array($request->status, ['completed', 'rejected'], true) || $request->artifact_ready_at) {
                    return;
                }
                $readyAt = now('UTC');
                $readyEvidence = [
                    'export_uuid' => $export->uuid,
                    'artifact_sha256' => $export->artifact_sha256,
                    'manifest_sha256' => hash('sha256', $this->json($export->manifest)),
                    'policy_sha256' => $export->privacy_policy_snapshot_sha256,
                    'purpose_code' => $export->purpose_code,
                    'recipient_code' => $export->recipient_code,
                    'overdue' => now('UTC')->gt($request->due_at),
                    'artifact_ready_at' => $readyAt->toIso8601String(),
                    'delivery_acknowledged' => false,
                ];
                $readyEvidenceSha256 = hash('sha256', CanonicalJson::encode($readyEvidence));
                $event = $this->privacyEvents->append($request, 'artifact_ready', $readyEvidence);
                $request->forceFill([
                    'status' => 'in_progress',
                    'artifact_ready_disk' => $export->artifact_disk,
                    'artifact_ready_path' => $export->artifact_path,
                    'artifact_ready_sha256' => $export->artifact_sha256,
                    'artifact_ready_evidence_sha256' => $readyEvidenceSha256,
                    'artifact_recipient_code' => $export->recipient_code,
                    'artifact_ready_at' => $readyAt,
                ])->save();
                $event->setRelation('privacyRequest', $request->fresh());
                $this->privacyOutbox->enqueuePrivacyEvent($event);
            }, 3);
        }

        return $export->fresh();
    }

    public function recordPrivacyExportFailure(ClinicalExport $export, Throwable $exception): void
    {
        if ($export->export_type !== 'privacy_rights_export' || ! $export->privacy_request_id) {
            return;
        }
        $export->loadMissing('study.tenant');
        DB::transaction(function () use ($export, $exception): void {
            $request = PrivacyRequest::query()->whereKey($export->privacy_request_id)->lockForUpdate()->firstOrFail();
            if (in_array($request->status, ['completed', 'rejected'], true) || $request->artifact_ready_at) {
                return;
            }
            $failedAt = now('UTC');
            $evidence = [
                'export_uuid' => $export->uuid,
                'exception_class' => $exception::class,
                'failure_message_sha256' => hash('sha256', $exception->getMessage()),
                'failed_at' => $failedAt->toIso8601String(),
                'retry_allowed' => true,
                'reject_action_available' => true,
            ];
            $evidenceSha256 = hash('sha256', CanonicalJson::encode($evidence));
            $event = $this->privacyEvents->append($request, 'export_failed', $evidence);
            $request->forceFill([
                'status' => 'in_progress',
                'artifact_failed_at' => $failedAt,
                'artifact_failure_evidence_sha256' => $evidenceSha256,
            ])->save();
            $event->setRelation('privacyRequest', $request->fresh());
            $this->privacyOutbox->enqueuePrivacyEvent($event);
            $this->audit->record(
                $export->study->tenant,
                $export->study,
                null,
                'privacy.request.export_failed',
                $request,
                [
                    'request_uuid' => $request->uuid,
                    'export_uuid' => $export->uuid,
                    'event_hash' => $event->event_hash,
                    'failure_evidence_sha256' => $evidenceSha256,
                ],
                'Privacy export build failed; request remains on the controlled retry or reject worklist',
            );
        }, 3);
    }

    /** Re-check immediately before a worker build or artifact download. */
    public function assertAccessAllowed(ClinicalExport $export): void
    {
        $export->loadMissing(['study', 'subject']);
        if ($export->export_type === 'privacy_rights_export') {
            if ($export->subject) {
                $this->privacyProcessing->assertSubjectProcessingAllowed(
                    $export->subject,
                    SubjectProcessingPurpose::PrivacyRights,
                );
            }

            return;
        }

        if ($export->subject) {
            $this->privacyProcessing->assertSubjectProcessingAllowed(
                $export->subject,
                SubjectProcessingPurpose::ClinicalExport,
            );

            return;
        }

        $this->privacyProcessing->assertStudySubjectProcessingAllowed(
            $export->study,
            SubjectProcessingPurpose::ClinicalExport,
        );
    }

    private function request(
        Study $study,
        ?Subject $subject,
        string $type,
        ?User $requester,
        ?Request $request,
        ?array $privacyBinding = null,
        bool $dispatch = true,
    ): ClinicalExport {
        $study->loadMissing('tenant');

        return DB::transaction(function () use ($study, $subject, $type, $requester, $request, $privacyBinding, $dispatch): ClinicalExport {
            $policy = $privacyBinding['policy'] ?? null;
            $export = ClinicalExport::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $study->tenant_id,
                'study_id' => $study->id,
                'subject_id' => $subject?->id,
                'privacy_policy_release_id' => $policy?->id,
                'privacy_request_id' => $privacyBinding['privacy_request_id'] ?? null,
                'export_type' => $type,
                'purpose_code' => $privacyBinding['purpose_code'] ?? null,
                'recipient_code' => $privacyBinding['recipient_code'] ?? null,
                'privacy_record_class' => $privacyBinding['record_class'] ?? null,
                'privacy_transfer_code' => $privacyBinding['transfer_code'] ?? null,
                'privacy_policy_snapshot_sha256' => $policy?->definition_sha256,
                'status' => 'queued',
                'requested_by' => $requester?->id,
                'requested_at' => now(),
            ]);
            $this->audit->record(
                $study->tenant,
                $study,
                $requester,
                'clinical_export.requested',
                $export,
                [
                    'export_uuid' => $export->uuid,
                    'export_type' => $type,
                    'subject_uuid' => $subject?->uuid,
                    'privacy_policy_uuid' => $policy?->uuid,
                    'privacy_policy_sha256' => $policy?->definition_sha256,
                    'purpose_code' => $privacyBinding['purpose_code'] ?? null,
                    'recipient_code' => $privacyBinding['recipient_code'] ?? null,
                    'record_class' => $privacyBinding['record_class'] ?? null,
                    'transfer_code' => $privacyBinding['transfer_code'] ?? null,
                ],
                'Controlled clinical data export requested',
                $request,
            );
            if ($dispatch) {
                BuildClinicalExport::dispatch($export->id)->afterCommit();
            }

            return $export;
        }, 3);
    }

    /** @return array{policy:PrivacyPolicyRelease,purpose_code:string,recipient_code:string,record_class:string,transfer_code:?string}|null */
    private function standardPrivacyBinding(Study $study): ?array
    {
        $policy = $this->privacyPolicies->activeFor($study);
        if (! $policy) {
            if ((bool) config('clinic.privacy.enforce_policy', false)) {
                throw new RuntimeException('Clinical export is fail-closed until an approved effective privacy policy exists.');
            }

            return null;
        }
        $purpose = (string) config('clinic.privacy.export_default_purpose', 'clinical_research');
        $recipient = (string) config('clinic.privacy.export_default_recipient', 'sponsor_authorized');
        $recordClass = (string) config('clinic.privacy.export_default_record_class', 'clinical_export');
        $configuredTransfer = trim((string) config('clinic.privacy.export_default_transfer', ''));
        $transfer = $configuredTransfer === '' ? null : $configuredTransfer;
        $this->privacyPolicies->assertAllows($policy, $purpose, $recordClass, $recipient, $transfer);

        return [
            'policy' => $policy,
            'purpose_code' => $purpose,
            'recipient_code' => $recipient,
            'record_class' => $recordClass,
            'transfer_code' => $transfer,
        ];
    }

    /** @return array<string, mixed>|null */
    private function archiveLifecycleBinding(ClinicalExport $export): ?array
    {
        if ($export->subject_id !== null || $export->export_type !== 'study_export') {
            return null;
        }
        $export->loadMissing('study');
        $study = $export->study;
        if (! in_array($study->status, [StudyStatus::Closed, StudyStatus::Archived], true)
            || ! $study->closed_at || $study->lock_generation < 1) {
            return null;
        }
        $snapshot = StudyCloseoutSnapshot::query()
            ->where('study_id', $study->id)
            ->where('lock_generation', $study->lock_generation)
            ->whereHas('approval')
            ->with('approval')
            ->orderByDesc('attempt')
            ->first();
        if (! $snapshot || ! $snapshot->approval) {
            return null;
        }

        return [
            'contract' => 'clinic-study-archive-binding.v1',
            'study_status' => $study->status->value,
            'lock_generation' => $study->lock_generation,
            'closed_at_utc' => $study->closed_at->utc()->toIso8601String(),
            'closeout_snapshot_uuid' => $snapshot->uuid,
            'closeout_manifest_sha256' => $snapshot->manifest_sha256,
            'closeout_approval_sha256' => $snapshot->approval->approval_sha256,
        ];
    }

    private function json(array $value): string
    {
        $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $encoded."\n";
    }

    private function zip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'clinic-export-');
        if ($path === false) {
            throw new RuntimeException('Could not create the temporary export archive.');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not open the temporary export archive.');
            }
            foreach ($files as $name => $contents) {
                $zip->addFromString($name, $contents);
            }
            $zip->close();

            $bytes = file_get_contents($path);
            if ($bytes === false) {
                throw new RuntimeException('Could not read the generated export archive.');
            }

            return $bytes;
        } finally {
            @unlink($path);
        }
    }

    private function readme(ClinicalExport $export): string
    {
        $brand = app(Branding::class);
        $product = $brand->isDefault('name') ? 'Clinic StrefaAnkiet eCRF' : $brand->name();

        return implode("\n", [
            $product.' controlled export',
            'Export UUID: '.$export->uuid,
            'Type: '.$export->export_type,
            'This archive intentionally excludes direct subject identifiers and staff contact details.',
            'Verify every content file against manifest.json and verify the archive SHA-256 recorded in the system audit trail.',
            $export->subject_id === null
                ? 'The tenant-audit-hash-index contains integrity linkage metadata only; study audit payloads are in audit-events.json.'
                : 'The audit hash index and audit-events.json are restricted to the exported subject record graph; the tenant cutoff hash is supplied only as an integrity anchor.',
            'offline-viewer.html is self-contained and can be opened without the '.($brand->isDefault('name') ? 'Clinic' : $product).' application.',
            'clinical-data.cdisc-odm-1.3.2.xml is a version-declared interchange artifact; validate it against the receiving organization profile before transfer.',
            '',
        ]);
    }
}
