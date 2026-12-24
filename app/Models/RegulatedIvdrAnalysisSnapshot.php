<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class RegulatedIvdrAnalysisSnapshot extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'execution_release_id', 'plan_version_id', 'plan_endpoint_id',
        'version', 'denominator', 'included_count', 'excluded_count', 'valid_count',
        'invalid_count', 'indeterminate_count', 'snapshot_payload', 'snapshot_sha256',
        'status', 'created_by', 'approved_by', 'approved_at',
    ];

    protected $hidden = ['snapshot_payload'];

    protected function casts(): array
    {
        return [
            'version' => 'integer', 'denominator' => 'integer', 'included_count' => 'integer',
            'excluded_count' => 'integer', 'valid_count' => 'integer', 'invalid_count' => 'integer',
            'indeterminate_count' => 'integer', 'snapshot_payload' => 'encrypted:array',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $snapshot): void {
            $from = (string) $snapshot->getOriginal('status');
            $allowed = ($from === 'building' && $snapshot->status === 'draft')
                || ($from === 'draft' && $snapshot->status === 'approved');
            if (! $allowed
                || $snapshot->isDirty([
                    'uuid', 'study_id', 'execution_release_id', 'plan_version_id', 'plan_endpoint_id',
                    'version', 'denominator', 'included_count', 'excluded_count', 'valid_count',
                    'invalid_count', 'indeterminate_count', 'snapshot_payload', 'snapshot_sha256', 'created_by',
                ])) {
                throw new LogicException('IVDR analysis snapshot may only be independently approved.');
            }
        });
        static::deleting(fn () => throw new LogicException('IVDR analysis snapshots cannot be deleted.'));
    }

    public function population(): HasMany
    {
        return $this->hasMany(RegulatedIvdrAnalysisPopulation::class, 'analysis_snapshot_id');
    }
}
