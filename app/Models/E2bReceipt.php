<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class E2bReceipt extends Model
{
    protected $table = 'regulated_e2b_receipts';

    protected $hidden = ['receipt_payload'];

    protected $fillable = [
        'uuid', 'transmission_id', 'receipt_type', 'sequence', 'adapter_identifier',
        'nonce', 'signed_at', 'request_body_sha256', 'signature_sha256',
        'receipt_payload', 'receipt_sha256', 'received_at',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'signed_at' => 'datetime',
            'received_at' => 'datetime',
            'receipt_payload' => 'encrypted:array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('E2B adapter receipts are append-only.'));
        static::deleting(fn () => throw new LogicException('E2B adapter receipts are append-only.'));
    }

    public function transmission(): BelongsTo
    {
        return $this->belongsTo(E2bTransmission::class, 'transmission_id');
    }
}
