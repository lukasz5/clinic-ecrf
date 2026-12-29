<?php

namespace App\Models;

use App\Services\Audit\CanonicalJson;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class StudyCloseoutSnapshot extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'uuid', 'study_id', 'study_build_release_id', 'lock_generation', 'attempt', 'snapshot',
        'snapshot_sha256', 'reconstruction_package', 'reconstruction_sha256', 'manifest',
        'manifest_sha256', 'reason', 'made_by', 'made_at', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'lock_generation' => 'integer',
            'attempt' => 'integer',
            'snapshot' => 'encrypted:array',
            'reconstruction_package' => 'encrypted:array',
            'manifest' => 'array',
            'made_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $snapshot): void {
            $study = Study::query()->find($snapshot->study_id);
            $build = StudyBuildRelease::query()->find($snapshot->study_build_release_id);
            if (! $study || ! $build || $study->active_study_build_release_id !== $build->id
                || $build->study_id !== $study->id) {
                throw new LogicException('Closeout snapshot must bind the active study build.');
            }
            if (! is_array($snapshot->snapshot) || ! is_array($snapshot->reconstruction_package)
                || ! is_array($snapshot->manifest)
                || ! hash_equals($snapshot->snapshot_sha256, hash('sha256', CanonicalJson::encode($snapshot->snapshot)))
                || ! hash_equals($snapshot->reconstruction_sha256, hash('sha256', CanonicalJson::encode($snapshot->reconstruction_package)))
                || ! hash_equals($snapshot->manifest_sha256, hash('sha256', CanonicalJson::encode($snapshot->manifest)))) {
                throw new LogicException('Closeout snapshot or manifest hash mismatch.');
            }
        });
        static::updating(fn () => throw new LogicException('Study closeout snapshots are immutable.'));
        static::deleting(fn () => throw new LogicException('Study closeout snapshots are immutable.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function build(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class, 'study_build_release_id');
    }

    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_by');
    }

    public function approval(): HasOne
    {
        return $this->hasOne(StudyCloseoutApproval::class);
    }
}
