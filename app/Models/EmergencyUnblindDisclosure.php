<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class EmergencyUnblindDisclosure extends Model
{
    protected $table = 'regulated_emergency_unblind_disclosures';

    protected $hidden = ['reason'];

    protected $appends = ['retrospective_review_status'];

    protected $fillable = [
        'uuid', 'study_id', 'randomization_id', 'disclosed_to', 'reason',
        'emergency_attested', 'reauthentication_method', 'mfa_verified',
        'reauthenticated_at', 'disclosed_at', 'payload_sha256',
    ];

    protected function casts(): array
    {
        return [
            'reason' => 'encrypted',
            'emergency_attested' => 'boolean',
            'mfa_verified' => 'boolean',
            'reauthenticated_at' => 'datetime',
            'disclosed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Emergency unblinding disclosure receipts are append-only.'));
        static::deleting(fn () => throw new LogicException('Emergency unblinding disclosure receipts are append-only.'));
    }

    public function randomization(): BelongsTo
    {
        return $this->belongsTo(RtmsRandomization::class, 'randomization_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disclosed_to');
    }

    public function review(): HasOne
    {
        return $this->hasOne(EmergencyUnblindReview::class, 'disclosure_id');
    }

    protected function retrospectiveReviewStatus(): Attribute
    {
        return Attribute::get(fn (): string => $this->review()->exists() ? 'reviewed' : 'pending');
    }
}
