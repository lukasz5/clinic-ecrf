<?php

namespace App\Services\Clinical;

use App\Enums\StudyStatus;
use App\Models\ArchiveCheckpoint;
use App\Models\AuditEvent;
use App\Models\ClinicalExport;
use App\Models\RecordRetentionPolicy;
use App\Models\Study;
use App\Models\StudyArchiveRequest;
use App\Models\StudyCloseoutApproval;
use App\Models\StudyCloseoutSnapshot;
use App\Models\StudyMembership;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Operations\ProviderReceiptVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class StudyArchiveService
{
    public function __construct(
        private readonly StudyCloseoutService $closeout,
        private readonly ProviderReceiptVerifier $providerReceipts,
        private readonly AuditTrailService $audit,
    ) {}

    public function prepare(
        Study $study,
        ArchiveCheckpoint $checkpoint,
        User $maker,
        string $password,
        string $reason,
        Request $request,
    ): StudyArchiveRequest {
        $this->reauthenticate($maker, $password);

        return DB::transaction(function () use ($study, $checkpoint, $maker, $reason, $request): StudyArchiveRequest {
            $this->repeatableRead();
            $lockedStudy = Study::query()->whereKey($study->id)->lockForUpdate()->with('tenant')->firstOrFail();
            $this->assertArchiveDelegation($lockedStudy, $maker);
            if ($lockedStudy->status !== StudyStatus::Closed) {
                $this->invalid('status', 'Zarchiwizować można tylko zamknięte badanie.');
            }
            if ($lockedStudy->lock_generation < 1 || ! $lockedStudy->closed_at || ! $lockedStudy->closed_by) {
                $this->invalid('status', 'W danych badania brakuje zapisu o blokadzie bazy albo o zamknięciu.');
            }
            if (StudyArchiveRequest::query()->where('study_id', $lockedStudy->id)
                ->where('lock_generation', $lockedStudy->lock_generation)
                ->where('status', '!=', 'rejected')->exists()) {
                $this->invalid('archive', 'Wniosek o archiwizację tego badania już istnieje.');
            }

            [$lockedCheckpoint, $export, $policy, $snapshot, $approval, $closeAudit] =
                $this->lockedEvidence($lockedStudy, $checkpoint->id);
            $this->assertEvidence(
                $lockedStudy,
                $lockedCheckpoint,
                $export,
                $policy,
                $snapshot,
                $approval,
                $closeAudit,
            );

            $requestedAt = now();
            $manifest = $this->evidenceManifest(
                $lockedStudy,
                $lockedCheckpoint,
                $export,
                $policy,
                $snapshot,
                $approval,
                $closeAudit,
                $maker,
                $requestedAt->utc()->toIso8601String(),
                $reason,
            );
            $archiveRequest = StudyArchiveRequest::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $lockedStudy->tenant_id,
                'study_id' => $lockedStudy->id,
                'study_closeout_snapshot_id' => $snapshot->id,
                'record_retention_policy_id' => $policy->id,
                'clinical_export_id' => $export->id,
                'archive_checkpoint_id' => $lockedCheckpoint->id,
                'lock_generation' => $lockedStudy->lock_generation,
                'status' => 'pending',
                'closeout_manifest_sha256' => $snapshot->manifest_sha256,
                'closeout_approval_sha256' => $approval->approval_sha256,
                'export_artifact_sha256' => $export->artifact_sha256,
                'export_manifest_sha256' => $lockedCheckpoint->manifest_sha256,
                'provider_signature_sha256' => $lockedCheckpoint->provider_signature_sha256,
                'evidence_manifest' => $manifest,
                'request_sha256' => hash('sha256', CanonicalJson::encode($manifest)),
                'reason' => $reason,
                'requested_by' => $maker->id,
                'requested_at' => $requestedAt,
            ]);
            $this->audit->record(
                $lockedStudy->tenant,
                $lockedStudy,
                $maker,
                'study.archive_requested',
                $archiveRequest,
                [
                    'archive_request_uuid' => $archiveRequest->uuid,
                    'lock_generation' => $archiveRequest->lock_generation,
                    'closeout_snapshot_uuid' => $snapshot->uuid,
                    'clinical_export_uuid' => $export->uuid,
                    'archive_checkpoint_uuid' => $lockedCheckpoint->uuid,
                    'request_sha256' => $archiveRequest->request_sha256,
                ],
                $reason,
                $request,
            );

            return $archiveRequest;
        }, 3);
    }

    public function approve(
        StudyArchiveRequest $archiveRequest,
        User $checker,
        string $password,
        string $attestation,
        Request $request,
    ): Study {
        $this->reauthenticate($checker, $password);

        return DB::transaction(function () use ($archiveRequest, $checker, $attestation, $request): Study {
            $this->repeatableRead();
            [$study, $lockedRequest] = $this->lockedDecision($archiveRequest, $checker);
            $maker = $lockedRequest->requester()->firstOrFail();
            if (! $this->hasArchiveDelegation($study, $maker)) {
                $this->invalid('archive', 'Osoba, która przygotowała wniosek, nie ma już wymaganej roli, szkolenia albo aktywnego konta. Odrzuć ten wniosek i przygotuj nowy.');
            }

            [$checkpoint, $export, $policy, $snapshot, $approval, $closeAudit] =
                $this->lockedEvidence($study, $lockedRequest->archive_checkpoint_id);
            if ($snapshot->id !== $lockedRequest->study_closeout_snapshot_id
                || $policy->id !== $lockedRequest->record_retention_policy_id
                || $export->id !== $lockedRequest->clinical_export_id
                || $checkpoint->id !== $lockedRequest->archive_checkpoint_id) {
                $this->invalid('archive', 'Wniosek nie odpowiada obecnemu eksportowi, kopii w archiwum albo podsumowaniu zamknięcia.');
            }
            $this->assertEvidence($study, $checkpoint, $export, $policy, $snapshot, $approval, $closeAudit);
            $expectedManifest = $this->evidenceManifest(
                $study,
                $checkpoint,
                $export,
                $policy,
                $snapshot,
                $approval,
                $closeAudit,
                $maker,
                $lockedRequest->requested_at->utc()->toIso8601String(),
                $lockedRequest->reason,
            );
            if (! hash_equals(
                hash('sha256', CanonicalJson::encode($expectedManifest)),
                (string) $lockedRequest->request_sha256,
            ) || CanonicalJson::encode($expectedManifest) !== CanonicalJson::encode($lockedRequest->evidence_manifest)) {
                $this->invalid('archive', 'Suma kontrolna wniosku nie zgadza się z danymi badania.');
            }

            $decisionAt = now();
            $authenticationMethod = 'password_reauthentication';
            $approvalPayload = StudyArchiveRequest::approvalPayload(
                $lockedRequest->uuid,
                $lockedRequest->request_sha256,
                $checker->uuid,
                $authenticationMethod,
                $decisionAt->utc()->toIso8601String(),
                $attestation,
            );
            $lockedRequest->update([
                'status' => 'approved',
                'approved_by' => $checker->id,
                'authentication_method' => $authenticationMethod,
                'authenticated_at' => $decisionAt,
                'attestation' => $attestation,
                'approval_sha256' => hash('sha256', CanonicalJson::encode($approvalPayload)),
                'approved_at' => $decisionAt,
            ]);
            $study->update([
                'status' => StudyStatus::Archived,
                'archived_at' => $decisionAt,
                'archived_by' => $checker->id,
                'study_archive_request_id' => $lockedRequest->id,
            ]);

            $this->audit->record(
                $study->tenant,
                $study,
                $checker,
                'study.archive_approved',
                $lockedRequest,
                [
                    'archive_request_uuid' => $lockedRequest->uuid,
                    'request_sha256' => $lockedRequest->request_sha256,
                    'approval_sha256' => $lockedRequest->approval_sha256,
                    'archive_checkpoint_uuid' => $checkpoint->uuid,
                ],
                $attestation,
                $request,
            );
            $this->audit->record(
                $study->tenant,
                $study,
                $checker,
                'study.archived',
                $study,
                [
                    'status_before' => StudyStatus::Closed->value,
                    'status_after' => StudyStatus::Archived->value,
                    'lock_generation' => $study->lock_generation,
                    'archive_request_uuid' => $lockedRequest->uuid,
                    'closeout_snapshot_uuid' => $snapshot->uuid,
                    'clinical_export_uuid' => $export->uuid,
                    'archive_checkpoint_uuid' => $checkpoint->uuid,
                ],
                $attestation,
                $request,
            );

            return $study->fresh();
        }, 3);
    }

    /**
     * Sends a wrong request back. The evidence is not checked here: a request
     * whose copy or export is no longer valid is exactly what has to be rejected.
     */
    public function reject(
        StudyArchiveRequest $archiveRequest,
        User $checker,
        string $password,
        string $reason,
        Request $request,
    ): StudyArchiveRequest {
        $this->reauthenticate($checker, $password);

        return DB::transaction(function () use ($archiveRequest, $checker, $reason, $request): StudyArchiveRequest {
            [$study, $lockedRequest] = $this->lockedDecision($archiveRequest, $checker);

            $decisionAt = now();
            $lockedRequest->update([
                'status' => 'rejected',
                'rejected_by' => $checker->id,
                'authentication_method' => 'password_reauthentication',
                'authenticated_at' => $decisionAt,
                'rejection_reason' => $reason,
                'rejected_at' => $decisionAt,
            ]);
            $this->audit->record(
                $study->tenant,
                $study,
                $checker,
                'study.archive_rejected',
                $lockedRequest,
                [
                    'archive_request_uuid' => $lockedRequest->uuid,
                    'request_sha256' => $lockedRequest->request_sha256,
                    'lock_generation' => $lockedRequest->lock_generation,
                ],
                $reason,
                $request,
            );

            return $lockedRequest;
        }, 3);
    }

    /**
     * The request and its study, locked for a decision of a second person.
     *
     * @return array{Study, StudyArchiveRequest}
     */
    private function lockedDecision(StudyArchiveRequest $archiveRequest, User $checker): array
    {
        $study = Study::query()->whereKey($archiveRequest->study_id)
            ->lockForUpdate()->with('tenant')->firstOrFail();
        $lockedRequest = StudyArchiveRequest::query()->whereKey($archiveRequest->id)
            ->lockForUpdate()->firstOrFail();
        $this->assertArchiveDelegation($study, $checker);
        if ($lockedRequest->status !== 'pending') {
            $this->invalid('archive', $lockedRequest->status === 'rejected'
                ? 'Ten wniosek jest już odrzucony. Przygotuj nowy.'
                : 'Ten wniosek jest już zatwierdzony.');
        }
        if ($lockedRequest->requested_by === $checker->id) {
            $this->invalid('checker', 'Decyzję podejmuje inna osoba niż ta, która przygotowała wniosek.');
        }
        if ($study->status !== StudyStatus::Closed
            || $study->lock_generation !== $lockedRequest->lock_generation) {
            $this->invalid('status', 'Stan badania zmienił się po przygotowaniu wniosku.');
        }

        return [$study, $lockedRequest];
    }

    /**
     * @return array{ArchiveCheckpoint, ClinicalExport, RecordRetentionPolicy, StudyCloseoutSnapshot, StudyCloseoutApproval, AuditEvent}
     */
    private function lockedEvidence(Study $study, int $checkpointId): array
    {
        $checkpoint = ArchiveCheckpoint::query()->whereKey($checkpointId)
            ->where('study_id', $study->id)->lockForUpdate()->first();
        if (! $checkpoint) {
            $this->invalid('archive_checkpoint', 'Ta kopia nie należy do tego badania.');
        }
        $export = ClinicalExport::query()->whereKey($checkpoint->clinical_export_id)
            ->lockForUpdate()->firstOrFail();
        $policy = RecordRetentionPolicy::query()
            ->where('tenant_id', $study->tenant_id)
            ->where('study_id', $study->id)
            ->where('record_class', 'clinical_data_archive')
            ->lockForUpdate()->first();
        if (! $policy) {
            $this->invalid('policy', 'Badanie nie ma okresu przechowywania dla rodzaju „Dane kliniczne i archiwum”.');
        }

        $snapshot = $this->closeout->assertApprovedForClose($study);
        $snapshot = StudyCloseoutSnapshot::query()->whereKey($snapshot->id)
            ->lockForUpdate()->firstOrFail();
        $approval = StudyCloseoutApproval::query()
            ->where('study_closeout_snapshot_id', $snapshot->id)
            ->lockForUpdate()->firstOrFail();
        $closeAudit = AuditEvent::query()
            ->where('study_id', $study->id)
            ->where('event_type', 'study.closed')
            ->where('entity_type', Study::class)
            ->where('entity_id', (string) $study->id)
            ->latest('id')->first();
        if (! $closeAudit) {
            $this->invalid('closeout', 'W historii działań nie ma zapisu o zamknięciu badania.');
        }

        return [$checkpoint, $export, $policy, $snapshot, $approval, $closeAudit];
    }

    private function assertEvidence(
        Study $study,
        ArchiveCheckpoint $checkpoint,
        ClinicalExport $export,
        RecordRetentionPolicy $policy,
        StudyCloseoutSnapshot $snapshot,
        StudyCloseoutApproval $approval,
        AuditEvent $closeAudit,
    ): void {
        if ($policy->tenant_id !== $study->tenant_id || $policy->study_id !== $study->id
            || $policy->record_class !== 'clinical_data_archive' || $policy->status !== 'approved'
            || ! $policy->approved_at || ! $policy->effective_from || $policy->effective_from->isFuture()
            || ! $policy->worm_required) {
            $this->invalid('policy', 'Archiwizacja wymaga zatwierdzonego okresu przechowywania dla rodzaju „Dane kliniczne i archiwum”.');
        }
        if ($snapshot->study_id !== $study->id || $snapshot->lock_generation !== $study->lock_generation
            || $approval->study_id !== $study->id || $approval->study_closeout_snapshot_id !== $snapshot->id) {
            $this->invalid('closeout', 'Podsumowanie zamknięcia nie dotyczy obecnej blokady bazy.');
        }
        if ($export->tenant_id !== $study->tenant_id || $export->study_id !== $study->id
            || $export->subject_id !== null || $export->export_type !== 'study_export'
            || $export->status !== 'completed' || ! $export->completed_at
            || ! $export->artifact_disk || ! $export->artifact_path
            || ! $this->validHash($export->artifact_sha256)
            || ! is_array($export->manifest)
            || $export->completed_at->lt($study->closed_at)) {
            $this->invalid('export', 'Potrzebny jest eksport całego badania utworzony po jego zamknięciu.');
        }

        $manifestHash = hash('sha256', CanonicalJson::encode($export->manifest));
        $archiveBinding = data_get($export->manifest, 'archive_lifecycle');
        if (data_get($export->manifest, 'manifest_version') !== 'clinic-certified-copy.v1'
            || data_get($export->manifest, 'export_uuid') !== $export->uuid
            || data_get($export->manifest, 'export_type') !== 'study_export'
            || data_get($export->manifest, 'study_uuid') !== $study->uuid
            || (int) data_get($export->manifest, 'cutoff_audit_event_id', -1) !== (int) $export->cutoff_audit_event_id
            || $export->cutoff_audit_event_id === null || $export->cutoff_audit_event_id < $closeAudit->id
            || ! is_array($archiveBinding)
            || ($archiveBinding['contract'] ?? null) !== 'clinic-study-archive-binding.v1'
            || ($archiveBinding['study_status'] ?? null) !== StudyStatus::Closed->value
            || (int) ($archiveBinding['lock_generation'] ?? -1) !== $study->lock_generation
            || ($archiveBinding['closed_at_utc'] ?? null) !== $study->closed_at->utc()->toIso8601String()
            || ($archiveBinding['closeout_snapshot_uuid'] ?? null) !== $snapshot->uuid
            || ! $this->sameHash($archiveBinding['closeout_manifest_sha256'] ?? null, $snapshot->manifest_sha256)
            || ! $this->sameHash($archiveBinding['closeout_approval_sha256'] ?? null, $approval->approval_sha256)) {
            $this->invalid('export', 'Eksport nie jest powiązany z podsumowaniem, na podstawie którego zamknięto badanie. Utwórz nowy eksport.');
        }

        if ($checkpoint->tenant_id !== $study->tenant_id || $checkpoint->study_id !== $study->id
            || $checkpoint->clinical_export_id !== $export->id
            || $checkpoint->status !== 'worm_evidence_recorded'
            || ! $checkpoint->verified_at || ! $checkpoint->provider_verified_at
            || ! $checkpoint->created_at
            || $checkpoint->verified_by === null || $checkpoint->verified_by === $checkpoint->created_by
            || $checkpoint->object_lock_mode !== 'COMPLIANCE'
            || ! $checkpoint->retention_until || ! $checkpoint->retention_until->isFuture()
            || ! $this->sameHash($checkpoint->artifact_sha256, $export->artifact_sha256)
            || ! $this->sameHash($checkpoint->manifest_sha256, $manifestHash)
            || (int) $checkpoint->cutoff_audit_event_id !== (int) $export->cutoff_audit_event_id
            || ! $this->validHash($checkpoint->provider_signature_sha256)
            || ! is_array($checkpoint->provider_receipt)
            || $checkpoint->created_at->lt($export->completed_at)
            || $checkpoint->verified_at->lt($checkpoint->created_at)) {
            $this->invalid('archive_checkpoint', 'Kopia w archiwum nie ma jeszcze potwierdzonej niezmienności albo różni się od eksportu.');
        }
        $configuredProvider = config('clinic.archive.provider_id');
        if (! is_string($configuredProvider) || $configuredProvider === ''
            || ! hash_equals($configuredProvider, (string) $checkpoint->worm_provider)) {
            $this->invalid('archive_checkpoint', 'Kopię potwierdzono dla innego archiwum niż ustawione teraz w programie.');
        }

        $signedPayload = $checkpoint->receiptPayload(
            $checkpoint->worm_provider,
            $checkpoint->provider_receipt_id,
            $checkpoint->object_version_id,
            $checkpoint->object_lock_mode,
            $checkpoint->retention_until,
        );
        $storedReceipt = $checkpoint->provider_receipt;
        $signature = $storedReceipt['provider_signature'] ?? null;
        unset($storedReceipt['provider_signature']);
        if (! is_string($signature)
            || CanonicalJson::encode($storedReceipt) !== CanonicalJson::encode($signedPayload)) {
            $this->invalid('archive_checkpoint', 'Zapisane potwierdzenie nie zgadza się z kopią w archiwum.');
        }
        try {
            $signatureHash = $this->providerReceipts->verify(
                $signedPayload,
                $signature,
                config('clinic.archive.receipt_public_key'),
            );
        } catch (RuntimeException) {
            $this->invalid('archive_checkpoint', 'Podpis potwierdzenia nie pasuje do klucza archiwum ustawionego w programie.');
        }
        if (! $this->sameHash($signatureHash, $checkpoint->provider_signature_sha256)) {
            $this->invalid('archive_checkpoint', 'Zapisany podpis potwierdzenia został zmieniony.');
        }
    }

    /** @return array<string, mixed> */
    private function evidenceManifest(
        Study $study,
        ArchiveCheckpoint $checkpoint,
        ClinicalExport $export,
        RecordRetentionPolicy $policy,
        StudyCloseoutSnapshot $snapshot,
        StudyCloseoutApproval $approval,
        AuditEvent $closeAudit,
        User $maker,
        string $requestedAt,
        string $reason,
    ): array {
        return [
            'contract' => 'clinic-study-archive-request.v1',
            'study' => [
                'uuid' => $study->uuid,
                'tenant_uuid' => $study->tenant->uuid,
                'lock_generation' => $study->lock_generation,
                'closed_at_utc' => $study->closed_at->utc()->toIso8601String(),
                'close_audit_event_uuid' => $closeAudit->uuid,
                'close_audit_event_hash' => $closeAudit->event_hash,
            ],
            'closeout' => [
                'snapshot_uuid' => $snapshot->uuid,
                'snapshot_sha256' => $snapshot->snapshot_sha256,
                'manifest_sha256' => $snapshot->manifest_sha256,
                'approval_sha256' => $approval->approval_sha256,
            ],
            'retention_policy' => [
                'uuid' => $policy->uuid,
                'record_class' => $policy->record_class,
                'retention_years' => $policy->retention_years,
                'worm_required' => $policy->worm_required,
                'approved_at_utc' => $policy->approved_at->utc()->toIso8601String(),
            ],
            'export' => [
                'uuid' => $export->uuid,
                'artifact_sha256' => $export->artifact_sha256,
                'manifest_sha256' => $checkpoint->manifest_sha256,
                'cutoff_audit_event_id' => $export->cutoff_audit_event_id,
                'completed_at_utc' => $export->completed_at->utc()->toIso8601String(),
            ],
            'archive_checkpoint' => [
                'uuid' => $checkpoint->uuid,
                'provider_id' => $checkpoint->worm_provider,
                'object_version_id' => $checkpoint->object_version_id,
                'provider_receipt_id' => $checkpoint->provider_receipt_id,
                'provider_signature_sha256' => $checkpoint->provider_signature_sha256,
                'object_lock_mode' => $checkpoint->object_lock_mode,
                'retention_until_utc' => $checkpoint->retention_until->utc()->toIso8601String(),
                'verified_at_utc' => $checkpoint->verified_at->utc()->toIso8601String(),
            ],
            'request' => [
                'maker_uuid' => $maker->uuid,
                'requested_at_utc' => $requestedAt,
                'reason' => $reason,
            ],
        ];
    }

    private function assertArchiveDelegation(Study $study, User $user): void
    {
        if ($user->tenant_id !== $study->tenant_id || $user->status !== 'active') {
            $this->invalid('archive', 'To konto nie jest aktywne w organizacji, która prowadzi badanie.');
        }
        if (! $this->hasArchiveDelegation($study, $user)) {
            $this->invalid('archive', 'Archiwizację przygotowuje i zatwierdza administrator sponsora lub menedżer danych z zakresem całego badania, aktualnym szkoleniem i aktualnym przeglądem dostępu.');
        }
    }

    private function hasArchiveDelegation(Study $study, User $user): bool
    {
        $membership = StudyMembership::query()
            ->where('study_id', $study->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereNull('study_site_id')
            ->whereIn('role', ['sponsor_admin', 'data_manager'])
            ->first();

        return $user->tenant_id === $study->tenant_id && $user->status === 'active'
            && $membership !== null && $membership->hasCurrentTraining() && $membership->hasCurrentAccessReview();
    }

    private function reauthenticate(User $actor, string $password): void
    {
        if (! Hash::check($password, $actor->password)) {
            $this->invalid('password', 'Hasło jest nieprawidłowe.');
        }
    }

    private function repeatableRead(): void
    {
        if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
    }

    private function validHash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value) === 1;
    }

    private function sameHash(mixed $expected, mixed $actual): bool
    {
        return $this->validHash($expected) && $this->validHash($actual)
            && hash_equals($expected, $actual);
    }

    private function invalid(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
