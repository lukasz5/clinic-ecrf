<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class StudyBuildActivation extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'uuid', 'study_id', 'study_build_release_id', 'previous_study_build_release_id',
        'protocol_amendment_id', 'sequence', 'build_manifest_sha256',
        'previous_manifest_sha256', 'reason', 'activated_by', 'activated_at',
    ];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'activated_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $activation): void {
            $release = StudyBuildRelease::query()->find($activation->study_build_release_id);
            if (! $release || $release->study_id !== $activation->study_id || $release->status !== 'approved'
                || ! hash_equals($release->manifest_sha256, (string) $activation->build_manifest_sha256)) {
                throw new LogicException('Invalid study build activation scope or manifest hash.');
            }
            if ($activation->previous_study_build_release_id !== null) {
                $previous = StudyBuildRelease::query()->find($activation->previous_study_build_release_id);
                if (! $previous || $previous->study_id !== $activation->study_id
                    || ! hash_equals($previous->manifest_sha256, (string) $activation->previous_manifest_sha256)) {
                    throw new LogicException('Invalid previous study build activation scope or manifest hash.');
                }
            }
        });
        static::updating(fn () => throw new LogicException('Study build activations are append-only.'));
        static::deleting(fn () => throw new LogicException('Study build activations are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function release(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class, 'study_build_release_id');
    }

    public function previousRelease(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class, 'previous_study_build_release_id');
    }

    public function protocolAmendment(): BelongsTo
    {
        return $this->belongsTo(ProtocolAmendment::class);
    }
}
