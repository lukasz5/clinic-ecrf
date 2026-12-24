<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class RtmsDesign extends Model
{
    protected $table = 'regulated_rtms_designs';

    protected $hidden = ['definition_payload'];

    protected $fillable = [
        'uuid', 'study_id', 'regulated_profile_id', 'study_build_release_id', 'version',
        'status', 'definition_payload', 'definition_sha256', 'profile_snapshot_sha256',
        'build_manifest_sha256', 'created_by', 'approved_by', 'approved_at', 'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer', 'definition_payload' => 'encrypted:array',
            'approved_at' => 'datetime', 'superseded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $design): void {
            if ($design->isDirty([
                'study_id', 'regulated_profile_id', 'study_build_release_id', 'version',
                'definition_payload', 'definition_sha256', 'profile_snapshot_sha256',
                'build_manifest_sha256', 'created_by',
            ])) {
                throw new LogicException('RTSM design definition is immutable. Create a new version.');
            }
            $from = (string) $design->getOriginal('status');
            if ($from === 'draft' && ($design->status !== 'active' || $design->approved_by === null
                || $design->approved_at === null || $design->approved_by === $design->created_by)) {
                throw new LogicException('RTSM design activation requires independent approval.');
            }
            if ($from === 'active' && ($design->status !== 'superseded' || $design->superseded_at === null)) {
                throw new LogicException('An active RTSM design may only be superseded.');
            }
            if (! in_array($from, ['draft', 'active'], true)) {
                throw new LogicException('Superseded RTSM designs are immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('RTSM designs are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(RegulatedStudyProfile::class, 'regulated_profile_id');
    }

    public function studyBuild(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class, 'study_build_release_id');
    }

    public function schedule(): HasOne
    {
        return $this->hasOne(RtmsSchedule::class, 'rtms_design_id');
    }
}
