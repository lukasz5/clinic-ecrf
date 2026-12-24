<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PvReconciliation extends Model
{
    protected $table = 'regulated_pv_reconciliations';

    protected $fillable = [
        'uuid', 'study_id', 'period_from', 'period_to', 'external_source', 'edc_case_count',
        'external_case_count', 'discrepancies', 'status', 'evidence_sha256', 'performed_by',
        'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return ['period_from' => 'date', 'period_to' => 'date', 'discrepancies' => 'array', 'approved_at' => 'datetime'];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    protected static function booted(): void
    {
        static::updating(function (self $reconciliation): void {
            if ($reconciliation->isDirty([
                'study_id', 'period_from', 'period_to', 'external_source', 'edc_case_count',
                'external_case_count', 'discrepancies', 'evidence_sha256', 'performed_by',
            ]) || $reconciliation->getOriginal('status') !== 'matched'
                || $reconciliation->status !== 'approved'
                || $reconciliation->approved_by === null
                || $reconciliation->approved_at === null
                || $reconciliation->approved_by === $reconciliation->performed_by) {
                throw new LogicException('PV reconciliation requires immutable evidence and independent controlled approval.');
            }
        });
        static::deleting(fn () => throw new LogicException('PV reconciliation evidence is append-only.'));
    }
}
