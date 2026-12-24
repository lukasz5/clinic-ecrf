<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrivacyDispositionItem extends Model
{
    use AppendOnlyRegulatedEvidence;

    public $timestamps = false;

    protected $fillable = [
        'uuid', 'privacy_disposition_plan_id', 'record_class',
        'discovered_groups', 'record_count', 'decision', 'basis_code',
        'record_retention_policy_id', 'policy_snapshot', 'legal_hold_uuids',
        'expires_at', 'evidence_sha256', 'item_sha256', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'discovered_groups' => 'array',
            'record_count' => 'integer',
            'policy_snapshot' => 'array',
            'legal_hold_uuids' => 'array',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(PrivacyDispositionPlan::class, 'privacy_disposition_plan_id');
    }

    public function retentionPolicy(): BelongsTo
    {
        return $this->belongsTo(RecordRetentionPolicy::class, 'record_retention_policy_id');
    }
}
