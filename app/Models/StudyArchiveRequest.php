<?php

namespace App\Models;

use App\Services\Audit\CanonicalJson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class StudyArchiveRequest extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'study_closeout_snapshot_id',
        'record_retention_policy_id', 'clinical_export_id', 'archive_checkpoint_id',
        'lock_generation', 'status', 'closeout_manifest_sha256',
        'closeout_approval_sha256', 'export_artifact_sha256', 'export_manifest_sha256',
        'provider_signature_sha256', 'evidence_manifest', 'request_sha256', 'reason',
        'requested_by', 'requested_at', 'approved_by', 'authentication_method',
        'authenticated_at', 'attestation', 'approval_sha256', 'approved_at',
        'rejected_by', 'rejected_at', 'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'lock_generation' => 'integer',
            'evidence_manifest' => 'array',
            'requested_at' => 'datetime',
            'authenticated_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $request): void {
            if ($request->status !== 'pending'
                || $request->approved_by !== null
                || $request->approved_at !== null
                || $request->rejected_by !== null
                || $request->rejected_at !== null
                || ! is_array($request->evidence_manifest)
                || ! hash_equals(
                    (string) $request->request_sha256,
                    hash('sha256', CanonicalJson::encode($request->evidence_manifest)),
                )) {
                throw new LogicException('Archive request must start pending with an integral evidence manifest.');
            }
        });

        static::updating(function (self $request): void {
            $immutable = [
                'uuid', 'tenant_id', 'study_id', 'study_closeout_snapshot_id',
                'record_retention_policy_id', 'clinical_export_id', 'archive_checkpoint_id',
                'lock_generation', 'closeout_manifest_sha256', 'closeout_approval_sha256',
                'export_artifact_sha256', 'export_manifest_sha256',
                'provider_signature_sha256', 'evidence_manifest', 'request_sha256',
                'reason', 'requested_by', 'requested_at', 'created_at',
            ];
            if ($request->getOriginal('status') !== 'pending'
                || ! in_array($request->status, ['approved', 'rejected'], true)
                || collect($immutable)->contains(fn (string $field): bool => $request->isDirty($field))) {
                throw new LogicException('Archive request only permits one decision on an unchanged pending request.');
            }
            if ($request->status === 'rejected') {
                self::assertCompleteRejection($request);

                return;
            }
            if ($request->approved_by === null
                || $request->approved_by === $request->requested_by
                || $request->authentication_method !== 'password_reauthentication'
                || $request->authenticated_at === null
                || blank($request->attestation)
                || $request->approved_at === null
                || $request->approved_at->lt($request->authenticated_at)
                || $request->authenticated_at->lt($request->requested_at)
                || $request->rejected_by !== null
                || $request->rejected_at !== null
                || $request->rejection_reason !== null) {
                throw new LogicException('Archive request only permits an independent, complete pending-to-approved decision.');
            }

            $checkerUuid = User::query()->whereKey($request->approved_by)->value('uuid');
            $payload = self::approvalPayload(
                $request->uuid,
                $request->request_sha256,
                (string) $checkerUuid,
                $request->authentication_method,
                $request->authenticated_at->utc()->toIso8601String(),
                $request->attestation,
            );
            if (! hash_equals(
                (string) $request->approval_sha256,
                hash('sha256', CanonicalJson::encode($payload)),
            )) {
                throw new LogicException('Archive approval hash mismatch.');
            }
        });

        static::deleting(fn () => throw new LogicException('Study archive requests are immutable evidence.'));
    }

    private static function assertCompleteRejection(self $request): void
    {
        if ($request->rejected_by === null
            || $request->rejected_by === $request->requested_by
            || $request->authentication_method !== 'password_reauthentication'
            || $request->authenticated_at === null
            || blank($request->rejection_reason)
            || $request->rejected_at === null
            || $request->rejected_at->lt($request->authenticated_at)
            || $request->authenticated_at->lt($request->requested_at)
            || $request->approved_by !== null
            || $request->attestation !== null
            || $request->approval_sha256 !== null
            || $request->approved_at !== null) {
            throw new LogicException('Archive request only permits an independent, complete pending-to-rejected decision.');
        }
    }

    /** @return array<string, string> */
    public static function approvalPayload(
        string $requestUuid,
        string $requestSha256,
        string $checkerUuid,
        string $authenticationMethod,
        string $authenticatedAt,
        string $attestation,
    ): array {
        return [
            'contract' => 'clinic-study-archive-approval.v1',
            'archive_request_uuid' => $requestUuid,
            'request_sha256' => $requestSha256,
            'checker_uuid' => $checkerUuid,
            'authentication_method' => $authenticationMethod,
            'authenticated_at' => $authenticatedAt,
            'attestation' => $attestation,
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function closeoutSnapshot(): BelongsTo
    {
        return $this->belongsTo(StudyCloseoutSnapshot::class, 'study_closeout_snapshot_id');
    }

    public function retentionPolicy(): BelongsTo
    {
        return $this->belongsTo(RecordRetentionPolicy::class, 'record_retention_policy_id');
    }

    public function clinicalExport(): BelongsTo
    {
        return $this->belongsTo(ClinicalExport::class);
    }

    public function archiveCheckpoint(): BelongsTo
    {
        return $this->belongsTo(ArchiveCheckpoint::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }
}
