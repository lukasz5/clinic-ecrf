<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class RegulatedMdrCapa extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'execution_release_id', 'reportability_snapshot_id',
        'sequence', 'root_cause', 'root_cause_method', 'owner_id', 'target_close_date',
        'definition_sha256', 'status', 'opened_by', 'opened_at', 'accepted_by', 'accepted_at',
    ];

    protected $hidden = ['root_cause'];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'root_cause' => 'encrypted', 'target_close_date' => 'date', 'opened_at' => 'datetime', 'accepted_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $capa): void {
            if ($capa->getOriginal('status') !== 'open' || $capa->status !== 'closed'
                || $capa->isDirty([
                    'uuid', 'study_id', 'study_site_id', 'execution_release_id', 'reportability_snapshot_id',
                    'sequence', 'root_cause', 'root_cause_method', 'owner_id', 'target_close_date',
                    'definition_sha256', 'opened_by', 'opened_at',
                ])) {
                throw new LogicException('CAPA may only move from open to independently closed.');
            }
        });
        static::deleting(fn () => throw new LogicException('CAPA records cannot be deleted.'));
    }

    public function actions(): HasMany
    {
        return $this->hasMany(RegulatedMdrCapaAction::class, 'capa_id');
    }

    public function effectivenessReviews(): HasMany
    {
        return $this->hasMany(RegulatedMdrCapaEffectivenessReview::class, 'capa_id');
    }
}
