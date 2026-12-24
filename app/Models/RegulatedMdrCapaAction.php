<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class RegulatedMdrCapaAction extends Model
{
    protected $fillable = [
        'uuid', 'capa_id', 'study_id', 'sequence', 'action_type', 'description', 'owner_id',
        'due_date', 'created_by', 'status', 'completion_evidence', 'completion_sha256', 'completed_by', 'completed_at',
    ];

    protected $hidden = ['description', 'completion_evidence'];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'description' => 'encrypted', 'completion_evidence' => 'encrypted', 'due_date' => 'date', 'completed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $action): void {
            if ($action->getOriginal('status') !== 'open' || $action->status !== 'completed'
                || $action->isDirty(['uuid', 'capa_id', 'study_id', 'sequence', 'action_type', 'description', 'owner_id', 'due_date', 'created_by'])) {
                throw new LogicException('CAPA action may only move from open to completed.');
            }
        });
        static::deleting(fn () => throw new LogicException('CAPA actions cannot be deleted.'));
    }
}
