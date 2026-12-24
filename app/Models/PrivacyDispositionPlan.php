<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class PrivacyDispositionPlan extends Model
{
    protected $fillable = [
        'uuid', 'privacy_request_id', 'tenant_id', 'study_id', 'state',
        'expected_item_count', 'discovery_manifest_sha256',
        'decision_evidence_sha256', 'snapshot', 'policy_snapshot_sha256',
        'snapshot_sha256', 'verification_sha256', 'finalized_at',
    ];

    protected function casts(): array
    {
        return [
            'expected_item_count' => 'integer',
            'snapshot' => 'array',
            'finalized_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $plan): void {
            if ($plan->getOriginal('state') === 'finalized') {
                throw new LogicException('Finalized privacy disposition plans are immutable.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('Privacy disposition plans are append-preserved.'));
    }

    public function privacyRequest(): BelongsTo
    {
        return $this->belongsTo(PrivacyRequest::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PrivacyDispositionItem::class);
    }
}
