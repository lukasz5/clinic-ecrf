<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DataReviewMark extends Model
{
    protected $fillable = [
        'uuid', 'crf_form_instance_id', 'review_type', 'field_path', 'scope_key',
        'revision', 'data_sha256', 'status', 'reviewed_by', 'reviewed_at', 'notes',
        'invalidated_at', 'invalidated_by_revision', 'invalidation_reason',
    ];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'invalidated_by_revision' => 'integer',
            'reviewed_at' => 'datetime',
            'invalidated_at' => 'datetime',
            'notes' => 'encrypted',
            'invalidation_reason' => 'encrypted',
        ];
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(CrfFormInstance::class, 'crf_form_instance_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
