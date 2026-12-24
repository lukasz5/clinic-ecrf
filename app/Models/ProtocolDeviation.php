<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ProtocolDeviation extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'subject_id', 'deviation_number',
        'category', 'title', 'description', 'priority', 'status', 'detected_at',
        'due_at', 'assigned_to', 'reported_by', 'corrective_action',
        'resolution_notes', 'resolved_at', 'closed_at',
    ];

    protected $appends = ['aging_days', 'is_overdue'];

    protected function casts(): array
    {
        return [
            'description' => 'encrypted',
            'corrective_action' => 'encrypted',
            'resolution_notes' => 'encrypted',
            'detected_at' => 'datetime',
            'due_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $deviation): void {
            if ($deviation->getOriginal('status') === 'closed') {
                throw new LogicException('Closed protocol deviations are immutable.');
            }
        });
        static::deleting(fn (self $deviation) => $deviation->status === 'closed'
            ? throw new LogicException('Closed protocol deviations cannot be deleted.')
            : null);
    }

    protected function agingDays(): Attribute
    {
        return Attribute::get(fn (): int => $this->detected_at
            ? (int) $this->detected_at->diffInDays($this->resolved_at ?? now())
            : 0);
    }

    protected function isOverdue(): Attribute
    {
        return Attribute::get(fn (): bool => $this->due_at !== null
            && $this->due_at->isPast()
            && ! in_array($this->status, ['resolved', 'closed'], true));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(StudySite::class, 'study_site_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }
}
