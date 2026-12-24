<?php

namespace App\Models;

use App\Services\Audit\CanonicalJson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class CrfSignature extends Model
{
    protected $fillable = [
        'uuid', 'signature_version', 'crf_form_instance_id', 'study_id', 'study_build_release_id',
        'study_site_id', 'generation', 'signer_id', 'signer_uuid_snapshot', 'signer_name_snapshot',
        'signer_role_snapshot', 'signer_site_uuid_snapshot', 'meaning', 'statement', 'attestation_code',
        'authentication_method', 'authenticated_at', 'data_sha256', 'form_schema_sha256',
        'signed_record_sha256', 'study_build_manifest_sha256', 'reason', 'signature_sha256',
        'signed_at', 'ip_address', 'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'signature_version' => 'integer',
            'generation' => 'integer',
            'authenticated_at' => 'datetime',
            'signed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $signature): void {
            if ($signature->signature_version < 2) {
                return;
            }
            $instance = CrfFormInstance::query()->with(['visit.subject', 'form', 'studyBuildRelease'])->find($signature->crf_form_instance_id);
            if (! $instance || $instance->study_id !== $signature->study_id
                || $instance->study_build_release_id !== $signature->study_build_release_id
                || $instance->visit->subject->study_site_id !== $signature->study_site_id
                || ! preg_match('/^[0-9a-f]{64}$/', (string) $signature->signed_record_sha256)
                || ! preg_match('/^[0-9a-f]{64}$/', (string) $signature->study_build_manifest_sha256)
                || ! preg_match('/^[0-9a-f]{64}$/', (string) $signature->signature_sha256)
                || trim((string) $signature->signer_name_snapshot) === ''
                || trim((string) $signature->signer_role_snapshot) === ''
                || trim((string) $signature->attestation_code) === '') {
                throw new LogicException('Electronic signature v2 scope or evidence is invalid.');
            }
            $record = [
                'contract' => 'clinic-crf-signature-record.v2',
                'instance_uuid' => $instance->uuid,
                'instance_revision' => $instance->revision,
                'signature_generation' => $instance->signature_generation,
                'data_sha256' => $signature->data_sha256,
                'form_schema_sha256' => $signature->form_schema_sha256,
                'study_build_uuid' => $instance->studyBuildRelease?->uuid,
                'study_build_manifest_sha256' => $signature->study_build_manifest_sha256,
            ];
            if (! hash_equals($signature->signed_record_sha256, hash('sha256', CanonicalJson::encode($record)))) {
                throw new LogicException('Signed record hash does not match the CRF/build snapshot.');
            }
            $evidence = [
                ...$record,
                'signer_uuid' => $signature->signer_uuid_snapshot,
                'signer_name' => $signature->signer_name_snapshot,
                'signer_role' => $signature->signer_role_snapshot,
                'signer_site_uuid' => $signature->signer_site_uuid_snapshot,
                'meaning' => $signature->meaning,
                'statement' => $signature->statement,
                'attestation_code' => $signature->attestation_code,
                'authentication_method' => $signature->authentication_method,
                'authenticated_at' => $signature->authenticated_at?->utc()->toIso8601String(),
                'signed_at' => $signature->signed_at?->utc()->toIso8601String(),
                'reason' => $signature->reason,
                'signed_record_sha256' => $signature->signed_record_sha256,
            ];
            if (! hash_equals($signature->signature_sha256, hash('sha256', CanonicalJson::encode($evidence)))) {
                throw new LogicException('Electronic signature evidence hash mismatch.');
            }
            if (self::query()->where('crf_form_instance_id', $signature->crf_form_instance_id)
                ->where('generation', $signature->generation)
                ->where('signer_id', $signature->signer_id)
                ->where('meaning', '!=', $signature->meaning)
                ->exists()) {
                throw new LogicException('Signature maker-checker segregation violation.');
            }
        });
        static::updating(fn () => throw new LogicException('Electronic signatures are append-only.'));
        static::deleting(fn () => throw new LogicException('Electronic signatures are append-only.'));
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(CrfFormInstance::class, 'crf_form_instance_id');
    }

    public function invalidation(): HasOne
    {
        return $this->hasOne(CrfSignatureInvalidation::class);
    }
}
