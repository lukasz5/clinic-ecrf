<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class TerminologyRelease extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'standard', 'version', 'language', 'publisher',
        'source_uri', 'content_sha256', 'license_evidence_reference', 'status',
        'imported_by', 'approved_by', 'approved_at', 'retired_at',
    ];

    protected $hidden = ['license_evidence_reference'];

    protected function casts(): array
    {
        return [
            'license_evidence_reference' => 'encrypted',
            'approved_at' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $release): void {
            if ($release->isDirty([
                'uuid', 'study_id', 'standard', 'version', 'language', 'publisher',
                'source_uri', 'content_sha256', 'license_evidence_reference', 'imported_by',
            ])) {
                throw new LogicException('Terminology release metadata are immutable. Import a new version.');
            }

            $from = (string) $release->getOriginal('status');
            $allowed = $from === 'draft' ? ['approved'] : ($from === 'approved' ? ['retired'] : []);
            if ($release->isDirty('status') && ! in_array($release->status, $allowed, true)) {
                throw new LogicException("Invalid terminology release transition {$from} -> {$release->status}.");
            }
            if ($from === 'retired' && $release->isDirty()) {
                throw new LogicException('Retired terminology releases are immutable.');
            }
        });

        static::deleting(fn () => throw new LogicException('Terminology releases are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(MedicalCodingAssignment::class);
    }
}
