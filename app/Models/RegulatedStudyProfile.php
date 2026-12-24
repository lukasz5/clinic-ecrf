<?php

namespace App\Models;

use App\Support\RegulatedTrustPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RegulatedStudyProfile extends Model
{
    protected $fillable = [
        'study_id', 'version', 'profile_code', 'features', 'status', 'configured_by',
        'activated_by', 'activated_at', 'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'features' => 'array',
            'activated_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (RegulatedStudyProfile $profile): void {
            if ($profile->status !== 'draft'
                || $profile->configured_by === null
                || $profile->activated_by !== null
                || $profile->activated_at !== null
                || $profile->superseded_at !== null) {
                throw new LogicException('Regulated profiles must start as an attributed draft.');
            }
            try {
                $normalized = RegulatedTrustPolicy::normalizeFeatures($profile->profile_code, $profile->features ?? []);
            } catch (\InvalidArgumentException $exception) {
                throw new LogicException($exception->getMessage(), previous: $exception);
            }
            if ($normalized !== $profile->features) {
                throw new LogicException('Regulated profile features must use the complete canonical feature map.');
            }
            if (! RegulatedTrustPolicy::actorCanManageStudy((int) $profile->configured_by, (int) $profile->study_id)) {
                throw new LogicException('Regulated profile configurer is not a current trained global manager.');
            }
        });
        static::updating(function (RegulatedStudyProfile $profile): void {
            $originalStatus = (string) $profile->getOriginal('status');
            $definitionFields = ['study_id', 'version', 'profile_code', 'features', 'configured_by'];
            if ($profile->isDirty($definitionFields)) {
                throw new LogicException('Regulated profile definitions are immutable. Create a new version.');
            }
            if ($originalStatus === 'draft' && $profile->status !== 'active') {
                throw new LogicException('Draft regulated profiles may only transition to active.');
            }
            if ($originalStatus === 'draft' && ($profile->activated_by === null
                || $profile->activated_by === $profile->configured_by
                || $profile->activated_at === null
                || $profile->superseded_at !== null
                || ! RegulatedTrustPolicy::actorCanManageStudy((int) $profile->activated_by, (int) $profile->study_id))) {
                throw new LogicException('Regulated profile activation requires an independent current trained global manager.');
            }
            if ($originalStatus === 'active' && $profile->status !== 'superseded') {
                throw new LogicException('Active regulated profiles may only transition to superseded.');
            }
            if ($originalStatus === 'active' && ($profile->superseded_at === null
                || ! RegulatedStudyProfile::query()
                    ->where('study_id', $profile->study_id)
                    ->where('status', 'draft')
                    ->where('version', '>', $profile->version)
                    ->exists())) {
                throw new LogicException('An active profile can only be superseded by a newer draft.');
            }
            if ($originalStatus === 'superseded') {
                throw new LogicException('Superseded regulated profiles are immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('Regulated profile versions are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
