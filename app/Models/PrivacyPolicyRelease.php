<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class PrivacyPolicyRelease extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'version', 'contract_version',
        'purpose_codes', 'article_6_basis', 'article_9_condition', 'record_classes',
        'recipients', 'transfers', 'definition_sha256', 'status', 'created_by',
        'approved_by', 'approved_at', 'effective_at',
    ];

    protected function casts(): array
    {
        return [
            'purpose_codes' => 'array',
            'record_classes' => 'array',
            'recipients' => 'array',
            'transfers' => 'array',
            'approved_at' => 'immutable_datetime',
            'effective_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $release): void {
            if ($release->getOriginal('status') === 'approved') {
                throw new LogicException('Approved privacy policy releases are immutable.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('Privacy policy releases are immutable evidence.'));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function privacyRequests(): HasMany
    {
        return $this->hasMany(PrivacyRequest::class);
    }

    public function processingRules(): HasMany
    {
        return $this->hasMany(PrivacyPolicyProcessingRule::class)->orderBy('purpose_code');
    }
}
