<?php

namespace App\Models;

use App\Support\RegulatedTrustPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class RegulatedAccessGrant extends Model
{
    protected $hidden = ['training_evidence_reference'];

    protected $fillable = [
        'study_id', 'user_id', 'study_site_id', 'scope', 'status', 'is_active',
        'training_evidence_reference', 'training_confirmed_at', 'training_confirmed_by',
        'expires_at', 'requested_by', 'requested_at', 'approved_by', 'approved_at', 'granted_by',
        'previous_grant_id', 'approval_evidence_sha256', 'revoked_by', 'revoked_at',
        'revocation_reason', 'revocation_evidence_sha256', 'expired_at',
        'superseded_by_grant_id', 'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'training_evidence_reference' => 'encrypted',
            'training_confirmed_at' => 'datetime',
            'expires_at' => 'datetime',
            'requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'revoked_at' => 'datetime',
            'expired_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $grant): void {
            $validPending = $grant->status === 'pending'
                && ! $grant->is_active
                && $grant->requested_by !== null
                && $grant->requested_at !== null
                && $grant->approved_by === null
                && $grant->approved_at === null
                && $grant->training_confirmed_by === null
                && $grant->training_confirmed_at === null
                && $grant->revoked_by === null
                && $grant->revoked_at === null
                && $grant->expired_at === null
                && $grant->superseded_by_grant_id === null
                && $grant->superseded_at === null;
            if (! $validPending) {
                throw new LogicException('Regulated access grants must start as pending requests.');
            }
            if (! RegulatedTrustPolicy::actorCanManageStudy((int) $grant->requested_by, (int) $grant->study_id)) {
                throw new LogicException('Regulated grant requester is not a current trained global manager.');
            }
        });
        static::updating(fn () => throw new LogicException('Regulated access grant state changes require an immutable lifecycle event.'));
        static::deleting(fn () => throw new LogicException('Regulated access grants are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(StudySite::class, 'study_site_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function previousGrant(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_grant_id');
    }

    public function successorGrant(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_grant_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(RegulatedAccessGrantEvent::class)->orderBy('sequence');
    }
}
