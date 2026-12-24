<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class MonitoringCapaAction extends Model
{
    protected $fillable = [
        'uuid', 'monitoring_finding_id', 'sequence', 'action_type', 'description',
        'owner_id', 'due_at', 'status', 'lifecycle_version', 'created_by',
        'completed_by', 'completed_at', 'completion_evidence_sha256',
        'verified_by', 'verified_at', 'effectiveness_confirmed', 'verification_reason',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'description' => 'encrypted',
            'due_at' => 'datetime',
            'lifecycle_version' => 'integer',
            'completed_at' => 'datetime',
            'verified_at' => 'datetime',
            'effectiveness_confirmed' => 'boolean',
            'verification_reason' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $action): void {
            if ($action->status !== 'planned' || $action->lifecycle_version !== 1
                || ! self::hasValidEvidenceState($action)) {
                throw new LogicException('Monitoring CAPA must be created in the initial planned state.');
            }
        });
        static::updating(function (self $action): void {
            $transition = $action->getOriginal('status').'->'.$action->status;
            if (! in_array($transition, [
                'planned->in_progress', 'planned->completed', 'in_progress->completed',
                'completed->verified', 'completed->rejected', 'rejected->in_progress',
            ], true)
                || $action->lifecycle_version !== ((int) $action->getOriginal('lifecycle_version')) + 1
                || $action->isDirty([
                    'monitoring_finding_id', 'sequence', 'action_type', 'description',
                    'owner_id', 'due_at', 'created_by', 'created_at',
                ])
                || ! self::hasValidEvidenceState($action)) {
                throw new LogicException('Monitoring CAPA definition or lifecycle is immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('Monitoring CAPA cannot be deleted.'));
    }

    public function finding(): BelongsTo
    {
        return $this->belongsTo(MonitoringFinding::class, 'monitoring_finding_id');
    }

    private static function hasValidEvidenceState(self $action): bool
    {
        $completionEmpty = $action->completed_by === null
            && $action->completed_at === null
            && $action->completion_evidence_sha256 === null;
        $verificationEmpty = $action->verified_by === null
            && $action->verified_at === null
            && $action->effectiveness_confirmed === null
            && $action->verification_reason === null;
        $completionValid = $action->completed_by !== null
            && $action->completed_at !== null
            && is_string($action->completion_evidence_sha256)
            && preg_match('/^[a-f0-9]{64}$/', $action->completion_evidence_sha256) === 1;

        return match ($action->status) {
            'planned', 'in_progress' => $completionEmpty && $verificationEmpty,
            'completed' => $completionValid && $verificationEmpty,
            'verified', 'rejected' => $completionValid
                && $action->verified_by !== null
                && $action->verified_at !== null
                && $action->verified_by !== $action->completed_by
                && $action->effectiveness_confirmed === ($action->status === 'verified')
                && is_string($action->verification_reason)
                && trim($action->verification_reason) !== '',
            default => false,
        };
    }
}
