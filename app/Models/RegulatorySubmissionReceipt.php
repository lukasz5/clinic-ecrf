<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RegulatorySubmissionReceipt extends Model
{
    protected $table = 'regulated_ctis_submission_receipts';

    protected $hidden = ['external_reference', 'receipt_payload'];

    protected $fillable = [
        'uuid', 'notification_id', 'submission_channel', 'external_reference', 'submitted_at',
        'receipt_payload', 'receipt_sha256', 'recorded_by', 'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'external_reference' => 'encrypted',
            'receipt_payload' => 'encrypted:array',
            'submitted_at' => 'datetime',
            'recorded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Manual submission receipts are append-only.'));
        static::deleting(fn () => throw new LogicException('Manual submission receipts are append-only.'));
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(RegulatoryNotification::class, 'notification_id');
    }
}
