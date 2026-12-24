<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ImpBatch extends Model
{
    protected $table = 'regulated_imp_batches';

    protected $hidden = ['qp_release_evidence'];

    protected $fillable = [
        'uuid', 'study_id', 'imp_product_id', 'batch_number', 'expires_at',
        'released_quantity', 'qp_status', 'qp_release_evidence', 'qp_evidence_sha256',
        'created_by', 'qp_decided_by', 'qp_decided_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'date', 'released_quantity' => 'integer',
            'qp_release_evidence' => 'encrypted:array', 'qp_decided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $batch): void {
            if ($batch->isDirty(['study_id', 'imp_product_id', 'batch_number', 'expires_at', 'released_quantity', 'created_by'])
                || $batch->getOriginal('qp_status') !== 'pending'
                || ! in_array($batch->qp_status, ['released', 'rejected'], true)
                || $batch->qp_release_evidence === null || $batch->qp_evidence_sha256 === null
                || $batch->qp_decided_by === null || $batch->qp_decided_at === null
                || $batch->qp_decided_by === $batch->created_by) {
                throw new LogicException('IMP batch requires an independent, evidenced QP decision.');
            }
        });
        static::deleting(fn () => throw new LogicException('IMP batches are append-only.'));
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(ImpProduct::class, 'imp_product_id');
    }
}
