<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class PvReconciliationRun extends Model
{
    protected $table = 'regulated_pv_reconciliation_runs';

    protected $hidden = ['source_snapshot', 'detached_signature'];

    protected $fillable = [
        'uuid', 'study_id', 'period_from', 'period_to', 'source_system', 'source_snapshot',
        'source_snapshot_sha256', 'signing_key_id', 'signature_algorithm', 'detached_signature',
        'line_count', 'unresolved_count', 'status', 'performed_by', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'period_from' => 'date', 'period_to' => 'date', 'source_snapshot' => 'encrypted:array',
            'detached_signature' => 'encrypted', 'line_count' => 'integer', 'unresolved_count' => 'integer',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $run): void {
            if ($run->isDirty([
                'study_id', 'period_from', 'period_to', 'source_system', 'source_snapshot',
                'source_snapshot_sha256', 'signing_key_id', 'signature_algorithm',
                'detached_signature', 'line_count', 'performed_by',
            ])) {
                throw new LogicException('PV reconciliation source snapshot is immutable.');
            }
            $from = (string) $run->getOriginal('status');
            if ($from === 'open' && ($run->status !== 'ready' || $run->unresolved_count !== 0)) {
                throw new LogicException('PV reconciliation cannot become ready with unresolved discrepancies.');
            }
            if ($from === 'ready' && ($run->status !== 'approved' || $run->unresolved_count !== 0
                || $run->approved_by === null || $run->approved_at === null
                || $run->approved_by === $run->performed_by)) {
                throw new LogicException('PV reconciliation approval must be independent.');
            }
            if (! in_array($from, ['open', 'ready'], true)) {
                throw new LogicException('Approved PV reconciliation is immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('PV reconciliation runs are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PvReconciliationItem::class, 'reconciliation_run_id')->orderBy('sequence');
    }
}
