<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class StudyBuildConsentRequirement extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'uuid', 'study_id', 'study_build_release_id', 'consent_document_id', 'study_site_id',
        'country_code', 'language_code', 'consent_type', 'required', 'effective_from',
        'effective_to', 'document_version', 'document_sha256', 'scope_key', 'definition_sha256',
        'materialized_by', 'materialized_at', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'required' => 'boolean',
            'effective_from' => 'datetime',
            'effective_to' => 'datetime',
            'materialized_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $requirement): void {
            $build = StudyBuildRelease::query()->find($requirement->study_build_release_id);
            $document = ConsentDocument::query()->find($requirement->consent_document_id);
            $included = $build && $document && collect($build->manifest['consent_documents'] ?? [])->contains(
                fn ($item): bool => is_array($item)
                    && ($item['uuid'] ?? null) === $document->uuid
                    && ($item['document_sha256'] ?? null) === $document->document_sha256,
            );
            if (! $included || $build->study_id !== $requirement->study_id
                || $document->study_id !== $requirement->study_id
                || $document->consent_type !== $requirement->consent_type
                || $document->version !== $requirement->document_version
                || $document->document_sha256 !== $requirement->document_sha256
                || ! preg_match('/^[0-9a-f]{64}$/', (string) $requirement->definition_sha256)) {
                throw new LogicException('Study build consent requirement scope is invalid.');
            }
        });
        static::updating(fn () => throw new LogicException('Study build consent requirements are append-only.'));
        static::deleting(fn () => throw new LogicException('Study build consent requirements are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function build(): BelongsTo
    {
        return $this->belongsTo(StudyBuildRelease::class, 'study_build_release_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(ConsentDocument::class, 'consent_document_id');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(StudySite::class, 'study_site_id');
    }
}
