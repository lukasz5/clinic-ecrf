<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ConsentDocument extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'country_code', 'language_code', 'consent_type',
        'version', 'title', 'document_sha256', 'status', 'requires_reconsent', 'effective_from',
        'effective_to', 'supersedes_consent_document_id', 'created_by', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'requires_reconsent' => 'boolean',
            'effective_from' => 'datetime',
            'effective_to' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $document): void {
            if ($document->getOriginal('approved_at') !== null) {
                $allowed = ['status', 'effective_to', 'updated_at'];
                $changed = array_keys($document->getDirty());
                $validRetirement = $document->status === 'retired'
                    && $document->effective_to !== null
                    && $document->getOriginal('effective_to') === null;
                $unchangedApproval = $document->status === 'approved' && ! $document->isDirty('effective_to');
                if (array_diff($changed, $allowed) !== [] || (! $validRetirement && ! $unchangedApproval)) {
                    throw new LogicException('Approved consent documents are immutable and may only be retired.');
                }
            }
        });
        static::deleting(fn (self $document) => $document->approved_at !== null
            ? throw new LogicException('Approved consent documents cannot be deleted.')
            : null);
    }

    public function languageCode(): string
    {
        return strtolower($this->language_code ?: 'pl');
    }

    /** Same scope rule as the consent gate: no restriction, or this site and country. */
    public function coversSite(StudySite $site): bool
    {
        return ($this->study_site_id === null || $this->study_site_id === $site->id)
            && ($this->country_code === null || strtoupper($this->country_code) === strtoupper((string) $site->country_code));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(StudySite::class, 'study_site_id');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_consent_document_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
