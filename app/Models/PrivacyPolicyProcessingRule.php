<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PrivacyPolicyProcessingRule extends Model
{
    protected $fillable = [
        'privacy_policy_release_id', 'purpose_code', 'article_6_basis',
        'article_9_condition', 'record_classes', 'recipients', 'transfers',
        'rule_sha256',
    ];

    protected function casts(): array
    {
        return [
            'record_classes' => 'array',
            'recipients' => 'array',
            'transfers' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('Privacy processing rules are immutable.'));
        static::deleting(fn (): never => throw new LogicException('Privacy processing rules are immutable evidence.'));
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(PrivacyPolicyRelease::class, 'privacy_policy_release_id');
    }
}
