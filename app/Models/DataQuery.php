<?php

namespace App\Models;

use App\Enums\QueryStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DataQuery extends Model
{
    protected $fillable = [
        'uuid', 'crf_form_instance_id', 'field_path', 'status', 'question', 'response',
        'priority', 'assigned_to', 'due_at', 'escalation_level', 'escalated_by',
        'escalated_at', 'opened_by', 'answered_by', 'resolved_by', 'opened_at',
        'answered_at', 'resolved_at', 'closed_by', 'closed_at', 'reopened_count',
        'reopened_by', 'reopened_at', 'lifecycle_version',
    ];

    protected function casts(): array
    {
        return [
            'status' => QueryStatus::class,
            'question' => 'encrypted', 'response' => 'encrypted',
            'due_at' => 'datetime',
            'escalation_level' => 'integer',
            'reopened_count' => 'integer',
            'lifecycle_version' => 'integer',
            'opened_at' => 'datetime', 'answered_at' => 'datetime', 'resolved_at' => 'datetime',
            'escalated_at' => 'datetime', 'closed_at' => 'datetime', 'reopened_at' => 'datetime',
        ];
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(CrfFormInstance::class, 'crf_form_instance_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function events(): HasMany
    {
        return $this->hasMany(QueryEvent::class)->orderBy('lifecycle_version');
    }
}
