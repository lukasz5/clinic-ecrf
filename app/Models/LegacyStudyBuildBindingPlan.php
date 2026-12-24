<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class LegacyStudyBuildBindingPlan extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'status', 'plan', 'plan_sha256', 'binding_count', 'issue_count',
        'generated_at', 'approved_by', 'approved_at', 'applied_at', 'result_sha256',
    ];

    protected function casts(): array
    {
        return [
            'plan' => 'encrypted:array',
            'binding_count' => 'integer',
            'issue_count' => 'integer',
            'generated_at' => 'datetime',
            'approved_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $plan): void {
            if ($plan->isDirty([
                'uuid', 'study_id', 'plan', 'plan_sha256', 'binding_count', 'issue_count', 'generated_at',
            ])) {
                throw new LogicException('Legacy binding plan payload is immutable.');
            }
            $from = (string) $plan->getOriginal('status');
            $allowed = match ($from) {
                'generated' => ['approved', 'rejected'],
                'approved' => ['applied'],
                default => [],
            };
            if ($plan->isDirty('status') && ! in_array($plan->status, $allowed, true)) {
                throw new LogicException("Invalid legacy binding plan transition {$from} -> {$plan->status}.");
            }
        });
        static::deleting(fn () => throw new LogicException('Legacy binding plans cannot be deleted.'));
    }
}
