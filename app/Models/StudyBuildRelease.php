<?php

namespace App\Models;

use App\Services\Audit\CanonicalJson;
use App\Support\RegulatedTrustPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class StudyBuildRelease extends Model
{
    protected $hidden = ['manifest_canonical'];

    protected $fillable = [
        'uuid', 'study_id', 'regulated_profile_id', 'protocol_amendment_id', 'version', 'protocol_version',
        'status', 'manifest', 'manifest_sha256', 'generated_by', 'approved_by',
        'approved_at', 'superseded_at',
        'manifest_canonical',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'protocol_version' => 'integer',
            'manifest' => 'array',
            'approved_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $release): void {
            $release->manifest_canonical ??= CanonicalJson::encode($release->manifest ?? []);
            if ($release->status !== 'draft'
                || $release->generated_by === null
                || $release->approved_by !== null
                || $release->approved_at !== null
                || $release->superseded_at !== null) {
                throw new LogicException('Study builds must start as an attributed draft.');
            }
            if (! RegulatedTrustPolicy::actorCanManageStudy((int) $release->generated_by, (int) $release->study_id)) {
                throw new LogicException('Study build generator is not a current trained global manager.');
            }
            if (! is_array($release->manifest)
                || ! hash_equals((string) $release->manifest_sha256, hash('sha256', $release->manifest_canonical))
                || $release->manifest_canonical !== CanonicalJson::encode($release->manifest)) {
                throw new LogicException('Study build manifest hash is invalid.');
            }
            if ($release->protocol_amendment_id === null) {
                return;
            }
            $amendment = ProtocolAmendment::query()->find($release->protocol_amendment_id);
            if (! $amendment || $amendment->study_id !== $release->study_id
                || $amendment->to_version !== $release->protocol_version) {
                throw new LogicException('Study build amendment scope or protocol version mismatch.');
            }
        });
        static::updating(function (self $release): void {
            if ($release->isDirty([
                'uuid', 'study_id', 'regulated_profile_id', 'version', 'protocol_version',
                'protocol_amendment_id', 'manifest', 'manifest_sha256', 'generated_by',
                'manifest_canonical',
            ])) {
                throw new LogicException('Study build snapshots are immutable. Generate a new release.');
            }

            $from = (string) $release->getOriginal('status');
            $allowed = $from === 'draft' ? ['approved'] : ($from === 'approved' ? ['superseded'] : []);
            if ($release->isDirty('status') && ! in_array($release->status, $allowed, true)) {
                throw new LogicException("Invalid study build transition {$from} -> {$release->status}.");
            }
            if ($from === 'superseded' && $release->isDirty()) {
                throw new LogicException('Superseded study builds are immutable.');
            }
            if ($from === 'draft' && ($release->approved_by === null
                || $release->approved_by === $release->generated_by
                || $release->approved_at === null
                || $release->superseded_at !== null
                || ! RegulatedTrustPolicy::actorCanManageStudy((int) $release->approved_by, (int) $release->study_id)
                || ! hash_equals((string) $release->manifest_sha256, hash('sha256', CanonicalJson::encode($release->manifest))))) {
                throw new LogicException('Study build approval requires an independent current manager and an intact manifest.');
            }
        });

        static::deleting(fn () => throw new LogicException('Study build releases are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(RegulatedStudyProfile::class, 'regulated_profile_id');
    }

    public function protocolAmendment(): BelongsTo
    {
        return $this->belongsTo(ProtocolAmendment::class);
    }
}
