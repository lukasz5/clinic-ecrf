<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ArchiveCheckpoint extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'clinical_export_id', 'status',
        'artifact_sha256', 'manifest_sha256', 'cutoff_audit_event_id', 'audit_chain_hash',
        'storage_disk', 'object_key', 'worm_provider', 'object_version_id',
        'provider_receipt_id', 'provider_receipt', 'provider_signature_sha256', 'provider_verified_at',
        'object_lock_mode', 'retention_until', 'legal_hold', 'created_by',
        'verified_by', 'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'retention_until' => 'datetime',
            'provider_receipt' => 'encrypted:array',
            'provider_verified_at' => 'datetime',
            'legal_hold' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    protected $hidden = ['provider_receipt'];

    protected static function booted(): void
    {
        static::saving(function (ArchiveCheckpoint $checkpoint): void {
            $evidenceFields = [
                'verified_at', 'verified_by', 'worm_provider', 'object_version_id',
                'provider_receipt_id', 'provider_receipt', 'provider_signature_sha256',
                'provider_verified_at', 'object_lock_mode',
            ];
            $hasWormEvidence = $checkpoint->status === 'worm_evidence_recorded'
                || collect($evidenceFields)->contains(fn (string $field): bool => $checkpoint->getAttribute($field) !== null);

            if (! $hasWormEvidence) {
                return;
            }

            $complete = $checkpoint->status === 'worm_evidence_recorded'
                && $checkpoint->verified_at !== null
                && $checkpoint->verified_by !== null
                && $checkpoint->created_by !== null
                && $checkpoint->verified_by !== $checkpoint->created_by
                && filled($checkpoint->worm_provider)
                && filled($checkpoint->object_version_id)
                && filled($checkpoint->provider_receipt_id)
                && is_array($checkpoint->provider_receipt)
                && $checkpoint->provider_receipt !== []
                && preg_match('/^[0-9a-f]{64}$/', (string) $checkpoint->provider_signature_sha256) === 1
                && $checkpoint->provider_verified_at !== null
                && $checkpoint->object_lock_mode === 'COMPLIANCE'
                && $checkpoint->retention_until !== null
                && ! $checkpoint->retention_until->lt($checkpoint->provider_verified_at);

            if (! $complete) {
                throw new LogicException('Verified archive requires complete independent provider-signed COMPLIANCE evidence.');
            }
        });
        static::updating(function (ArchiveCheckpoint $checkpoint): void {
            if ($checkpoint->getOriginal('verified_at') !== null && $checkpoint->isDirty()) {
                throw new LogicException('Verified archive checkpoints are immutable.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('Archive checkpoints cannot be deleted.'));
    }

    /**
     * The document signed by whoever keeps the archive. It is verified when the
     * confirmation is saved and once more when the study is archived.
     *
     * @return array<string, string>
     */
    public function receiptPayload(
        string $provider,
        string $receiptId,
        string $versionId,
        string $lockMode,
        CarbonInterface $retentionUntil,
    ): array {
        return [
            'archive_checkpoint_uuid' => $this->uuid,
            'artifact_sha256' => $this->artifact_sha256,
            'manifest_sha256' => $this->manifest_sha256,
            'object_key_sha256' => hash('sha256', $this->object_key),
            'provider_id' => $provider,
            'provider_receipt_id' => $receiptId,
            'object_version_id' => $versionId,
            'object_lock_mode' => $lockMode,
            'retention_until' => $retentionUntil->toImmutable()->utc()->toIso8601String(),
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function clinicalExport(): BelongsTo
    {
        return $this->belongsTo(ClinicalExport::class);
    }
}
