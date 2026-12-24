<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class RegulatedSubmission extends Model
{
    protected $fillable = [
        'uuid', 'plan_version_id', 'jurisdiction_id', 'study_id', 'sequence',
        'submission_number', 'submission_type', 'channel', 'package_manifest',
        'package_sha256', 'status', 'created_by', 'approved_by', 'approved_at',
        'submitted_by', 'submitted_at', 'authority_reference',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'package_manifest' => 'encrypted:array',
            'approved_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $submission): void {
            if ($submission->isDirty([
                'plan_version_id', 'jurisdiction_id', 'study_id', 'sequence',
                'submission_number', 'submission_type', 'channel', 'package_manifest',
                'package_sha256', 'created_by',
            ])) {
                throw new LogicException('Regulated submission packages are immutable.');
            }

            $before = (string) $submission->getOriginal('status');
            if ($before === 'draft' && ($submission->status !== 'approved'
                || $submission->approved_by === null
                || $submission->approved_at === null
                || $submission->approved_by === $submission->created_by)) {
                throw new LogicException('Submission approval requires an independent user.');
            }
            if ($before === 'approved' && ($submission->status !== 'submitted'
                || $submission->submitted_by === null
                || $submission->submitted_at === null
                || $submission->authority_reference === null)) {
                throw new LogicException('Approved submission may only be recorded as manually submitted.');
            }
            if ($before === 'submitted' && ! in_array($submission->status, ['accepted', 'rejected'], true)) {
                throw new LogicException('Submitted evidence may only become accepted or rejected through a receipt.');
            }
            if (in_array($before, ['accepted', 'rejected'], true)) {
                throw new LogicException('Terminal regulated submissions are immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('Regulated submissions are append-only.'));
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RegulatedPlanVersion::class, 'plan_version_id');
    }

    public function jurisdiction(): BelongsTo
    {
        return $this->belongsTo(RegulatedPlanJurisdiction::class, 'jurisdiction_id');
    }

    public function artifacts(): BelongsToMany
    {
        return $this->belongsToMany(
            RegulatedArtifact::class,
            'regulated_submission_artifacts',
            'submission_id',
            'artifact_id',
        )->withPivot(['sequence', 'purpose'])->withTimestamps();
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(RegulatedSubmissionReceipt::class, 'submission_id');
    }
}
