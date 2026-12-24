<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ReconsentTask extends Model
{
    protected $appends = ['effective_status'];

    protected $fillable = [
        'uuid', 'study_id', 'protocol_amendment_id', 'subject_id', 'consent_document_id', 'status',
        'due_at', 'assigned_to', 'subject_consent_id', 'decided_at',
    ];

    private const TERMINAL_STATUSES = ['completed', 'declined', 'cancelled', 'rejected'];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $task): void {
            if (in_array($task->getOriginal('status'), self::TERMINAL_STATUSES, true)) {
                throw new LogicException('Terminal re-consent tasks are immutable.');
            }
        });
        static::deleting(fn (self $task) => in_array($task->status, self::TERMINAL_STATUSES, true)
            ? throw new LogicException('Terminal re-consent tasks cannot be deleted.')
            : null);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function amendment(): BelongsTo
    {
        return $this->belongsTo(ProtocolAmendment::class, 'protocol_amendment_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function consentDocument(): BelongsTo
    {
        return $this->belongsTo(ConsentDocument::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function consent(): BelongsTo
    {
        return $this->belongsTo(SubjectConsent::class, 'subject_consent_id');
    }

    public function isBlocking(): bool
    {
        return in_array($this->status, ['pending', 'overdue', 'declined'], true);
    }

    protected function effectiveStatus(): Attribute
    {
        return Attribute::get(fn (): string => in_array($this->status, ['pending', 'overdue'], true) && $this->due_at?->isPast()
            ? 'overdue'
            : $this->status);
    }
}
