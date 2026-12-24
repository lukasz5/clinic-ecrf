<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegulatedSafetyMedicalReview extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $hidden = ['notes'];

    protected $fillable = [
        'uuid', 'safety_case_version_id', 'sequence', 'decision', 'notes',
        'reviewed_by', 'reviewed_at', 'payload_sha256',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'notes' => 'encrypted',
            'reviewed_at' => 'datetime',
        ];
    }

    public function caseVersion(): BelongsTo
    {
        return $this->belongsTo(RegulatedSafetyCaseVersion::class, 'safety_case_version_id');
    }
}
