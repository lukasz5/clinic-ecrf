<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegulatedArtifact extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $hidden = ['storage_path'];

    protected $fillable = [
        'uuid', 'plan_version_id', 'study_id', 'artifact_type', 'original_name',
        'media_type', 'content_bytes', 'content_sha256', 'content_address',
        'storage_disk', 'storage_path', 'manifest', 'manifest_sha256',
        'recorded_by', 'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'content_bytes' => 'integer',
            'manifest' => 'encrypted:array',
            'recorded_at' => 'datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RegulatedPlanVersion::class, 'plan_version_id');
    }
}
