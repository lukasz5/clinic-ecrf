<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SoftFreeze extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'scope_type', 'subject_id', 'crf_form_instance_id',
        'status', 'reason', 'created_by', 'frozen_at', 'release_reason',
        'released_by', 'released_at',
    ];

    protected function casts(): array
    {
        return [
            'reason' => 'encrypted',
            'release_reason' => 'encrypted',
            'frozen_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $freeze): void {
            if ($freeze->getOriginal('status') === 'released') {
                throw new LogicException('Released soft freezes are immutable.');
            }
        });
        static::deleting(fn (self $freeze) => $freeze->status === 'released'
            ? throw new LogicException('Released soft freezes cannot be deleted.')
            : null);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function formInstance(): BelongsTo
    {
        return $this->belongsTo(CrfFormInstance::class, 'crf_form_instance_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }
}
