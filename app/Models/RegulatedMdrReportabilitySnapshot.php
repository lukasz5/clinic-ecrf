<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RegulatedMdrReportabilitySnapshot extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'execution_release_id', 'mdr_safety_version_id',
        'device_incident_id', 'classification', 'reportability', 'owner_id', 'clock_started_at',
        'initial_due_at', 'follow_up_due_at', 'deadline_policy_version', 'snapshot_payload',
        'payload_sha256', 'finalized_by', 'finalized_at',
    ];

    protected $hidden = ['snapshot_payload'];

    protected function casts(): array
    {
        return [
            'snapshot_payload' => 'encrypted:array', 'clock_started_at' => 'datetime',
            'initial_due_at' => 'datetime', 'follow_up_due_at' => 'datetime', 'finalized_at' => 'datetime',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(RegulatedMdrSafetyVersion::class, 'mdr_safety_version_id');
    }

    public function capas(): HasMany
    {
        return $this->hasMany(RegulatedMdrCapa::class, 'reportability_snapshot_id');
    }
}
