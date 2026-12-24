<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PrivacyActionReceipt extends Model
{
    protected $fillable = [
        'uuid', 'privacy_request_id', 'external_action_id', 'action',
        'action_sha256', 'state', 'result_privacy_request_event_id',
        'result_request_status', 'result_payload', 'result_sha256', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'result_payload' => 'array',
            'completed_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $receipt): void {
            if ($receipt->getOriginal('state') === 'completed') {
                throw new LogicException('Completed privacy action receipts are immutable.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('Privacy action receipts are append-preserved.'));
    }

    public function privacyRequest(): BelongsTo
    {
        return $this->belongsTo(PrivacyRequest::class);
    }

    public function resultEvent(): BelongsTo
    {
        return $this->belongsTo(PrivacyRequestEvent::class, 'result_privacy_request_event_id');
    }
}
