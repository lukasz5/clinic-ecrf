<?php

namespace App\Models;

use App\Casts\CanonicalJsonDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RegulatedExecutionRelease extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'plan_version_id', 'study_build_release_id', 'plan_type',
        'version', 'status', 'manifest', 'manifest_sha256', 'created_by', 'approved_by',
        'approved_at', 'superseded_by_id', 'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'manifest' => CanonicalJsonDocument::class,
            'approved_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $release): void {
            if ($release->isDirty([
                'uuid', 'study_id', 'plan_version_id', 'study_build_release_id', 'plan_type',
                'version', 'manifest', 'manifest_sha256', 'created_by',
            ])) {
                throw new LogicException('Execution release definition is immutable. Create a new release.');
            }

            $from = (string) $release->getOriginal('status');
            $allowed = $from === 'draft' ? ['active'] : ($from === 'active' ? ['superseded'] : []);
            if (! in_array($release->status, $allowed, true)) {
                throw new LogicException("Invalid execution release transition {$from} -> {$release->status}.");
            }
            if ($from === 'draft' && ($release->approved_by === null
                || $release->approved_at === null
                || $release->approved_by === $release->created_by)) {
                throw new LogicException('Execution release activation requires independent approval.');
            }
            if ($from === 'active' && ($release->superseded_by_id === null || $release->superseded_at === null)) {
                throw new LogicException('Active execution releases may only be superseded by a successor.');
            }
        });
        static::deleting(fn () => throw new LogicException('Execution releases are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RegulatedPlanVersion::class, 'plan_version_id');
    }

    public function studyBuild(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class, 'study_build_release_id');
    }
}
