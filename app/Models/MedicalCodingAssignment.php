<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class MedicalCodingAssignment extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'source_type', 'source_id', 'source_field', 'version',
        'source_term', 'source_term_sha256', 'terminology_release_id', 'code',
        'preferred_term', 'code_metadata', 'rationale', 'status', 'coded_by',
        'reviewed_by', 'reviewed_at', 'superseded_at',
    ];

    protected $hidden = ['source_term', 'preferred_term', 'rationale'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'source_term' => 'encrypted',
            'preferred_term' => 'encrypted',
            'rationale' => 'encrypted',
            'code_metadata' => 'array',
            'reviewed_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $assignment): void {
            if ($assignment->isDirty([
                'uuid', 'study_id', 'source_type', 'source_id', 'source_field', 'version',
                'source_term', 'source_term_sha256', 'terminology_release_id', 'code',
                'preferred_term', 'code_metadata', 'rationale', 'coded_by',
            ])) {
                throw new LogicException('Coding decisions are immutable. Create a new version.');
            }

            $from = (string) $assignment->getOriginal('status');
            $allowed = $from === 'proposed'
                ? ['approved', 'rejected']
                : ($from === 'approved' ? ['superseded'] : []);
            if ($assignment->isDirty('status') && ! in_array($assignment->status, $allowed, true)) {
                throw new LogicException("Invalid coding transition {$from} -> {$assignment->status}.");
            }
            if (in_array($from, ['rejected', 'superseded'], true) && $assignment->isDirty()) {
                throw new LogicException('Final coding decisions are immutable.');
            }
        });

        static::deleting(fn () => throw new LogicException('Coding decisions are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function terminologyRelease(): BelongsTo
    {
        return $this->belongsTo(TerminologyRelease::class);
    }
}
