<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class RegulatedSafetyCaseVersion extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $hidden = ['canonical_payload'];

    protected $fillable = [
        'uuid', 'study_id', 'safety_case_id', 'source_followup_id', 'version',
        'version_type', 'schema_version', 'canonical_payload', 'payload_sha256',
        'created_by', 'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'canonical_payload' => 'encrypted:array',
            'recorded_at' => 'datetime',
        ];
    }

    public function safetyCase(): BelongsTo
    {
        return $this->belongsTo(RegulatedSafetyCase::class, 'safety_case_id');
    }

    public function sourceFollowup(): BelongsTo
    {
        return $this->belongsTo(RegulatedSafetyFollowup::class, 'source_followup_id');
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(RegulatedSafetyAssessment::class, 'safety_case_version_id');
    }

    public function medicalReviews(): HasMany
    {
        return $this->hasMany(RegulatedSafetyMedicalReview::class, 'safety_case_version_id');
    }

    public function susarSnapshot(): HasOne
    {
        return $this->hasOne(SusarSnapshot::class, 'safety_case_version_id');
    }
}
