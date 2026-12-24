<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ImpReconciliation extends Model
{
    protected $table = 'regulated_imp_reconciliations';

    protected $hidden = ['counts_snapshot', 'unresolved_items'];

    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'imp_batch_id', 'reconciliation_type',
        'cutoff_at', 'counts_snapshot', 'unresolved_items', 'unresolved_count',
        'snapshot_sha256', 'status', 'prepared_by', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'cutoff_at' => 'datetime', 'counts_snapshot' => 'encrypted:array',
            'unresolved_items' => 'encrypted:array', 'unresolved_count' => 'integer',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $reconciliation): void {
            if ($reconciliation->isDirty([
                'study_id', 'study_site_id', 'imp_batch_id', 'reconciliation_type', 'cutoff_at',
                'counts_snapshot', 'unresolved_items', 'unresolved_count', 'snapshot_sha256', 'prepared_by',
            ]) || $reconciliation->getOriginal('status') !== 'ready' || $reconciliation->status !== 'approved'
                || $reconciliation->unresolved_count !== 0 || $reconciliation->approved_by === null
                || $reconciliation->approved_at === null || $reconciliation->approved_by === $reconciliation->prepared_by) {
                throw new LogicException('IMP reconciliation requires zero unresolved items and independent approval.');
            }
        });
        static::deleting(fn () => throw new LogicException('IMP reconciliations are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
