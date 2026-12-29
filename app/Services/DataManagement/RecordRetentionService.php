<?php

namespace App\Services\DataManagement;

use App\Models\ArchiveCheckpoint;
use App\Models\ClinicalExport;
use App\Models\InboundClinicalMessage;
use App\Models\LegalHold;
use App\Models\RecordRetentionPolicy;
use App\Models\Study;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Operations\ProviderReceiptVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class RecordRetentionService
{
    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly ProviderReceiptVerifier $providerReceipts,
    ) {}

    public function createPolicy(Study $study, array $data, User $actor, Request $request): RecordRetentionPolicy
    {
        $existing = RecordRetentionPolicy::query()
            ->where('tenant_id', $study->tenant_id)->where('study_id', $study->id)
            ->where('record_class', $data['record_class'])->first();
        if ($existing?->approved_at !== null) {
            throw ValidationException::withMessages(['record_class' => 'Ten okres przechowywania jest już zatwierdzony i nie można go zmienić.']);
        }

        return DB::transaction(function () use ($study, $data, $actor, $request, $existing): RecordRetentionPolicy {
            $policy = $existing ?? new RecordRetentionPolicy;
            $policy->fill([
                'uuid' => $policy->uuid ?: (string) Str::uuid(),
                'tenant_id' => $study->tenant_id,
                'study_id' => $study->id,
                'record_class' => $data['record_class'],
                'retention_years' => $data['retention_years'],
                'disposition_action' => $data['disposition_action'],
                'worm_required' => (bool) $data['worm_required'],
                'status' => 'draft',
                'created_by' => $actor->id,
            ])->save();
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'retention.policy_drafted', $policy, [
                'policy_uuid' => $policy->uuid,
                'record_class' => $policy->record_class,
                'retention_years' => $policy->retention_years,
                'worm_required' => $policy->worm_required,
            ], 'Retention policy drafted', $request);

            return $policy;
        }, 3);
    }

    public function approvePolicy(RecordRetentionPolicy $policy, User $actor, string $password, Request $request): RecordRetentionPolicy
    {
        $this->reauthenticate($actor, $password);
        if ($policy->created_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Okres przechowywania zatwierdza inna osoba niż ta, która go zapisała.']);
        }

        return DB::transaction(function () use ($policy, $actor, $request): RecordRetentionPolicy {
            $locked = RecordRetentionPolicy::query()->whereKey($policy->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft' || $locked->approved_at !== null) {
                throw ValidationException::withMessages(['status' => 'Ten okres przechowywania jest już zatwierdzony.']);
            }
            $locked->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now(), 'effective_from' => now()]);
            $locked->loadMissing(['tenant', 'study']);
            $this->audit->record($locked->tenant, $locked->study, $actor, 'retention.policy_approved', $locked, [
                'policy_uuid' => $locked->uuid,
                'record_class' => $locked->record_class,
                'retention_years' => $locked->retention_years,
                'worm_required' => $locked->worm_required,
            ], 'Independent retention policy approval', $request);

            return $locked->fresh();
        }, 3);
    }

    public function placeHold(Study $study, array $data, User $actor, Request $request): LegalHold
    {
        [$subjectId, $scopeId] = $this->resolveHoldScope($study, $data);

        return DB::transaction(function () use ($study, $data, $actor, $request, $subjectId, $scopeId): LegalHold {
            $hold = LegalHold::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $study->tenant_id,
                'study_id' => $study->id,
                'subject_id' => $subjectId,
                'scope_type' => $data['scope_type'],
                'scope_id' => $scopeId,
                'reason' => $data['reason'],
                'status' => 'active',
                'placed_by' => $actor->id,
                'placed_at' => now(),
            ]);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'retention.legal_hold_placed', $hold, [
                'legal_hold_uuid' => $hold->uuid,
                'scope_type' => $hold->scope_type,
                'scope_id' => $hold->scope_id,
            ], $data['reason'], $request);
            $this->refreshMessageHoldProjection($study);

            return $hold;
        }, 3);
    }

    public function releaseHold(LegalHold $hold, User $actor, string $password, string $reason, Request $request): LegalHold
    {
        $this->reauthenticate($actor, $password);
        if ($hold->placed_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Blokadę zwalnia inna osoba niż ta, która ją włączyła.']);
        }

        return DB::transaction(function () use ($hold, $actor, $reason, $request): LegalHold {
            $locked = LegalHold::query()->whereKey($hold->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'active' || $locked->released_at !== null) {
                throw ValidationException::withMessages(['status' => 'Ta blokada jest już zwolniona.']);
            }
            $locked->update(['status' => 'released', 'released_by' => $actor->id, 'released_at' => now(), 'release_reason' => $reason]);
            $locked->loadMissing(['tenant', 'study']);
            $this->audit->record($locked->tenant, $locked->study, $actor, 'retention.legal_hold_released', $locked, [
                'legal_hold_uuid' => $locked->uuid,
                'scope_type' => $locked->scope_type,
                'scope_id' => $locked->scope_id,
            ], $reason, $request);
            $this->refreshMessageHoldProjection($locked->study);

            return $locked->fresh();
        }, 3);
    }

    public function stageArchive(ClinicalExport $export, User $actor, Request $request): ArchiveCheckpoint
    {
        $export->loadMissing(['study.tenant']);
        if ($export->status !== 'completed' || ! $export->artifact_disk || ! $export->artifact_path || ! $export->artifact_sha256) {
            throw ValidationException::withMessages(['export' => 'W archiwum można zapisać tylko ukończony eksport z sumą kontrolną.']);
        }
        $policy = RecordRetentionPolicy::query()
            ->where('study_id', $export->study_id)->where('record_class', 'clinical_data_archive')
            ->where('status', 'approved')->first();
        if (! $policy) {
            throw ValidationException::withMessages(['policy' => 'Najpierw zapisz i zatwierdź okres przechowywania dla rodzaju „Dane kliniczne i archiwum”.']);
        }
        if (ArchiveCheckpoint::query()->where('clinical_export_id', $export->id)->exists()) {
            throw ValidationException::withMessages(['export' => 'Ten eksport jest już w archiwum.']);
        }

        $targetDisk = (string) config('clinic.archive.disk', 'local');
        if (app()->environment('production') && $targetDisk === $export->artifact_disk) {
            throw ValidationException::withMessages(['archive' => 'Archiwum musi być oddzielone od dysku programu. Administrator serwera ustawia je w zmiennej ECRF_ARCHIVE_DISK.']);
        }
        $targetPath = 'regulated-archives/'.$export->study->uuid.'/'.$export->uuid.'.zip';
        $archivedHash = $this->copyToArchive($export, $targetDisk, $targetPath);

        return DB::transaction(function () use ($export, $actor, $request, $policy, $targetDisk, $targetPath, $archivedHash): ArchiveCheckpoint {
            $hold = LegalHold::query()->where('study_id', $export->study_id)->where('status', 'active')->exists();
            $checkpoint = ArchiveCheckpoint::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $export->tenant_id,
                'study_id' => $export->study_id,
                'clinical_export_id' => $export->id,
                'status' => 'pending_worm_evidence',
                'artifact_sha256' => $archivedHash,
                'manifest_sha256' => hash('sha256', CanonicalJson::encode($export->manifest ?? [])),
                'cutoff_audit_event_id' => $export->cutoff_audit_event_id,
                'audit_chain_hash' => data_get($export->manifest, 'tenant_chain_cutoff_hash'),
                'storage_disk' => $targetDisk,
                'object_key' => $targetPath,
                'retention_until' => now()->addYears($policy->retention_years),
                'legal_hold' => $hold,
                'created_by' => $actor->id,
            ]);
            $this->audit->record($export->study->tenant, $export->study, $actor, 'retention.archive_staged', $checkpoint, [
                'archive_checkpoint_uuid' => $checkpoint->uuid,
                'export_uuid' => $export->uuid,
                'artifact_sha256' => $checkpoint->artifact_sha256,
                'manifest_sha256' => $checkpoint->manifest_sha256,
                'storage_disk' => $targetDisk,
                'object_key_sha256' => hash('sha256', $targetPath),
                'retention_until' => $checkpoint->retention_until?->toIso8601String(),
                'legal_hold' => $checkpoint->legal_hold,
            ], 'Archive copied and verified by read-after-write hash; WORM evidence still required', $request);

            return $checkpoint;
        }, 3);
    }

    public function recordWormEvidence(ArchiveCheckpoint $checkpoint, array $evidence, User $actor, Request $request): ArchiveCheckpoint
    {
        $this->reauthenticate($actor, $evidence['password']);
        if ($checkpoint->created_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Kopię potwierdza inna osoba niż ta, która ją zapisała w archiwum.']);
        }
        $signedPayload = $this->receiptPayload($checkpoint, $evidence);
        try {
            $signatureHash = $this->providerReceipts->verify(
                $signedPayload,
                $evidence['provider_signature'],
                config('clinic.archive.receipt_public_key'),
            );
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['provider_signature' => 'Podpis nie pasuje. Podpisz plik pobrany po wpisaniu tych samych danych, bez żadnych zmian w jego treści, kluczem archiwum tej instalacji.']);
        }

        return DB::transaction(function () use ($checkpoint, $evidence, $actor, $request, $signedPayload, $signatureHash): ArchiveCheckpoint {
            $locked = ArchiveCheckpoint::query()->whereKey($checkpoint->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending_worm_evidence' || $locked->verified_at !== null) {
                throw ValidationException::withMessages(['status' => 'Ta kopia jest już potwierdzona.']);
            }
            $locked->update([
                'status' => 'worm_evidence_recorded',
                'worm_provider' => $evidence['worm_provider'],
                'object_version_id' => $evidence['object_version_id'],
                'provider_receipt_id' => $evidence['provider_receipt_id'],
                'provider_receipt' => $signedPayload + ['provider_signature' => $evidence['provider_signature']],
                'provider_signature_sha256' => $signatureHash,
                'provider_verified_at' => now(),
                'object_lock_mode' => $evidence['object_lock_mode'],
                'retention_until' => $evidence['retention_until'],
                'verified_by' => $actor->id,
                'verified_at' => now(),
            ]);
            $locked->loadMissing(['tenant', 'study']);
            $this->audit->record($locked->tenant, $locked->study, $actor, 'retention.worm_evidence_recorded', $locked, [
                'archive_checkpoint_uuid' => $locked->uuid,
                'provider' => $locked->worm_provider,
                'object_version_id_sha256' => hash('sha256', (string) $locked->object_version_id),
                'provider_receipt_id_sha256' => hash('sha256', (string) $locked->provider_receipt_id),
                'provider_signature_sha256' => $locked->provider_signature_sha256,
                'object_lock_mode' => $locked->object_lock_mode,
                'retention_until' => $locked->retention_until?->toIso8601String(),
                'artifact_sha256' => $locked->artifact_sha256,
            ], 'Independent operator verified a checksum-bound, provider-signed COMPLIANCE receipt', $request);

            return $locked->fresh();
        }, 3);
    }

    /** Whether this installation can check a confirmation signed by its archive. */
    public function archiveConfigured(): bool
    {
        return filled(config('clinic.archive.provider_id'))
            && $this->providerReceipts->acceptsKey(config('clinic.archive.receipt_public_key'));
    }

    /**
     * Exact bytes to be signed outside the application.
     *
     * @param  array<string, mixed>  $evidence
     */
    public function receiptDocument(ArchiveCheckpoint $checkpoint, array $evidence): string
    {
        return CanonicalJson::encode($this->receiptPayload($checkpoint, $evidence));
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array<string, string>
     */
    private function receiptPayload(ArchiveCheckpoint $checkpoint, array $evidence): array
    {
        if ($checkpoint->status !== 'pending_worm_evidence' || $checkpoint->verified_at !== null) {
            throw ValidationException::withMessages(['status' => 'Ta kopia jest już potwierdzona.']);
        }
        if ($evidence['object_lock_mode'] !== 'COMPLIANCE') {
            throw ValidationException::withMessages(['object_lock_mode' => 'Archiwum musi blokować zmiany w trybie COMPLIANCE.']);
        }
        if (! $this->archiveConfigured()) {
            throw ValidationException::withMessages(['worm_provider' => 'Archiwum nie jest jeszcze ustawione. Administrator serwera uzupełnia ECRF_ARCHIVE_PROVIDER_ID i ECRF_ARCHIVE_RECEIPT_PUBLIC_KEY.']);
        }
        if (! hash_equals((string) config('clinic.archive.provider_id'), (string) $evidence['worm_provider'])) {
            throw ValidationException::withMessages(['worm_provider' => 'Nazwa archiwum jest inna niż w ustawieniach programu.']);
        }
        if ($checkpoint->retention_until && $evidence['retention_until']->lt($checkpoint->retention_until)) {
            throw ValidationException::withMessages(['retention_until' => 'Blokada w archiwum jest krótsza niż zatwierdzony okres przechowywania. Musi trwać co najmniej do '.$checkpoint->retention_until->format('Y-m-d').'.']);
        }

        return $checkpoint->receiptPayload(
            $evidence['worm_provider'],
            $evidence['provider_receipt_id'],
            $evidence['object_version_id'],
            $evidence['object_lock_mode'],
            $evidence['retention_until'],
        );
    }

    /** Copies the export and reads it back; returns the checksum of what the archive holds. */
    private function copyToArchive(ClinicalExport $export, string $targetDisk, string $targetPath): string
    {
        $source = Storage::disk($export->artifact_disk)->exists($export->artifact_path)
            ? Storage::disk($export->artifact_disk)->readStream($export->artifact_path)
            : null;
        if (! is_resource($source)) {
            throw ValidationException::withMessages(['export' => 'Pliku tego eksportu nie ma już na dysku. Utwórz nowy eksport.']);
        }
        try {
            if (! Storage::disk($targetDisk)->put($targetPath, $source)) {
                throw new RuntimeException('Archive storage rejected the artifact.');
            }
            $archived = Storage::disk($targetDisk)->readStream($targetPath);
            if (! is_resource($archived)) {
                throw new RuntimeException('Could not read the archived artifact for verification.');
            }
            $hash = hash_init('sha256');
            hash_update_stream($hash, $archived);
            fclose($archived);
            $archivedHash = hash_final($hash);
        } catch (Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages(['archive' => 'Nie udało się zapisać kopii w archiwum. Administrator serwera znajdzie przyczynę w dzienniku programu.']);
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
        }
        if (! hash_equals($export->artifact_sha256, $archivedHash)) {
            throw ValidationException::withMessages(['archive' => 'Kopia w archiwum różni się od eksportu. Utwórz nowy eksport i zapisz go ponownie.']);
        }

        return $archivedHash;
    }

    private function reauthenticate(User $actor, string $password): void
    {
        if (! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages(['password' => 'Hasło jest nieprawidłowe.']);
        }
    }

    private function resolveHoldScope(Study $study, array $data): array
    {
        $scopeType = (string) $data['scope_type'];
        $scopeId = isset($data['scope_id']) ? trim((string) $data['scope_id']) : '';
        if ($scopeType === 'study') {
            return [null, null];
        }
        if ($scopeId === '') {
            throw ValidationException::withMessages(['scope_id' => 'Wybrany zakres blokady wymaga identyfikatora.']);
        }
        if ($scopeType === 'subject') {
            $subject = Subject::query()
                ->where('study_id', $study->id)
                ->where(fn ($query) => $query
                    ->where('uuid', $scopeId)
                    ->orWhere('subject_key', $scopeId)
                    ->when(ctype_digit($scopeId), fn ($ids) => $ids->orWhereKey((int) $scopeId)))
                ->first();
            if (! $subject) {
                throw ValidationException::withMessages(['scope_id' => 'Uczestnik nie należy do tego badania.']);
            }

            return [$subject->id, $subject->uuid];
        }

        return [null, $scopeId];
    }

    private function refreshMessageHoldProjection(Study $study): void
    {
        $messages = InboundClinicalMessage::query()
            ->whereHas('integration', fn ($query) => $query->where('study_id', $study->id));
        (clone $messages)->update(['legal_hold' => false]);
        $holds = LegalHold::query()->where('study_id', $study->id)->where('status', 'active')->get();
        if ($holds->contains('scope_type', 'study')) {
            $messages->update(['legal_hold' => true]);

            return;
        }
        $subjectIds = $holds->where('scope_type', 'subject')->pluck('subject_id')->filter()->all();
        if ($subjectIds !== []) {
            (clone $messages)->whereHas('reconciliations', fn ($query) => $query->whereIn('subject_id', $subjectIds))
                ->update(['legal_hold' => true]);
        }
        $entityIds = $holds->where('scope_type', 'entity')->pluck('scope_id')->filter()->all();
        if ($entityIds !== []) {
            (clone $messages)->where(fn ($query) => $query->whereIn('uuid', $entityIds)->orWhereIn('external_message_id', $entityIds))
                ->update(['legal_hold' => true]);
        }
    }
}
