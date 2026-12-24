<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SusarSnapshot extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $table = 'regulated_susar_snapshots';

    protected $hidden = ['snapshot_payload'];

    protected $fillable = [
        'uuid', 'study_id', 'safety_case_version_id', 'decision',
        'fatal_or_life_threatening', 'clock_started_at', 'initial_due_at',
        'follow_up_due_at', 'deadline_policy_version', 'snapshot_payload',
        'payload_sha256', 'finalized_by', 'finalized_at',
    ];

    protected function casts(): array
    {
        return [
            'fatal_or_life_threatening' => 'boolean',
            'clock_started_at' => 'datetime',
            'initial_due_at' => 'datetime',
            'follow_up_due_at' => 'datetime',
            'snapshot_payload' => 'encrypted:array',
            'finalized_at' => 'datetime',
        ];
    }

    public function caseVersion(): BelongsTo
    {
        return $this->belongsTo(RegulatedSafetyCaseVersion::class, 'safety_case_version_id');
    }

    public function transmissions(): HasMany
    {
        return $this->hasMany(E2bTransmission::class, 'susar_snapshot_id');
    }
}
