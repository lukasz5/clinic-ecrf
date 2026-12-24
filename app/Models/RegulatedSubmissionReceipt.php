<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegulatedSubmissionReceipt extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $fillable = [
        'uuid', 'submission_id', 'artifact_id', 'plan_version_id', 'study_id',
        'sequence', 'receipt_type', 'authority_reference', 'received_at', 'payload',
        'payload_sha256', 'receipt_sha256', 'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'received_at' => 'datetime',
            'payload' => 'encrypted:array',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(RegulatedSubmission::class, 'submission_id');
    }

    public function artifact(): BelongsTo
    {
        return $this->belongsTo(RegulatedArtifact::class, 'artifact_id');
    }
}
