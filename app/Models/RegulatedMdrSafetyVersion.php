<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RegulatedMdrSafetyVersion extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'execution_release_id', 'device_incident_id',
        'device_id', 'device_unit_id', 'version', 'version_type', 'classification',
        'schema_version', 'canonical_payload', 'payload_sha256', 'created_by', 'recorded_at',
    ];

    protected $hidden = ['canonical_payload'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'canonical_payload' => 'encrypted:array', 'recorded_at' => 'datetime'];
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(DeviceIncident::class, 'device_incident_id');
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(RegulatedSafetyAssessment::class, 'mdr_safety_version_id');
    }
}
