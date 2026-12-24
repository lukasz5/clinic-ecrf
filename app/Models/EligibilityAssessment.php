<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class EligibilityAssessment extends Model
{
    protected $fillable = [
        'uuid', 'subject_id', 'criteria_version', 'eligible', 'responses',
        'attestation', 'assessed_by', 'assessed_at',
    ];

    protected function casts(): array
    {
        return [
            'eligible' => 'boolean',
            'responses' => 'encrypted:array',
            'assessed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Eligibility assessments are append-only.'));
        static::deleting(fn () => throw new LogicException('Eligibility assessments are append-only.'));
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function assessor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assessed_by');
    }
}
