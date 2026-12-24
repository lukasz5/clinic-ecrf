<?php

namespace App\Models;

use App\Services\Audit\CanonicalJson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class StudyCloseoutApproval extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'uuid', 'study_closeout_snapshot_id', 'study_id', 'approved_by', 'authentication_method',
        'authenticated_at', 'attestation', 'snapshot_sha256', 'manifest_sha256',
        'approval_sha256', 'approved_at', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'authenticated_at' => 'datetime',
            'approved_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $approval): void {
            $snapshot = StudyCloseoutSnapshot::query()->find($approval->study_closeout_snapshot_id);
            if (! $snapshot || $snapshot->study_id !== $approval->study_id
                || $snapshot->made_by === $approval->approved_by
                || $snapshot->snapshot_sha256 !== $approval->snapshot_sha256
                || $snapshot->manifest_sha256 !== $approval->manifest_sha256) {
                throw new LogicException('Invalid closeout approval or maker-checker segregation.');
            }
            $payload = [
                'snapshot_uuid' => $snapshot->uuid,
                'snapshot_sha256' => $approval->snapshot_sha256,
                'manifest_sha256' => $approval->manifest_sha256,
                'checker_uuid' => User::query()->whereKey($approval->approved_by)->value('uuid'),
                'authentication_method' => $approval->authentication_method,
                'authenticated_at' => $approval->authenticated_at?->utc()->toIso8601String(),
                'attestation' => $approval->attestation,
            ];
            if (! hash_equals($approval->approval_sha256, hash('sha256', CanonicalJson::encode($payload)))) {
                throw new LogicException('Closeout approval hash mismatch.');
            }
        });
        static::updating(fn () => throw new LogicException('Study closeout approvals are append-only.'));
        static::deleting(fn () => throw new LogicException('Study closeout approvals are append-only.'));
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(StudyCloseoutSnapshot::class, 'study_closeout_snapshot_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
