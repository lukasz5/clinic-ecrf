<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PvReconciliationItem extends Model
{
    protected $table = 'regulated_pv_reconciliation_items';

    protected $hidden = ['source_line_snapshot', 'resolution_notes'];

    protected $fillable = [
        'uuid', 'reconciliation_run_id', 'sequence', 'case_number', 'safety_case_version_id',
        'e2b_transmission_id', 'external_message_identifier', 'external_ack_code', 'local_ack_code',
        'discrepancy_type', 'status', 'owner_id', 'due_at', 'source_line_snapshot',
        'source_line_sha256', 'resolution_code', 'resolution_notes', 'resolution_evidence_sha256',
        'resolved_by', 'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer', 'due_at' => 'datetime', 'source_line_snapshot' => 'encrypted:array',
            'resolution_notes' => 'encrypted', 'resolved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $item): void {
            if ($item->isDirty([
                'reconciliation_run_id', 'sequence', 'case_number', 'safety_case_version_id',
                'e2b_transmission_id', 'external_message_identifier', 'external_ack_code',
                'local_ack_code', 'discrepancy_type', 'owner_id', 'due_at',
                'source_line_snapshot', 'source_line_sha256',
            ]) || $item->getOriginal('status') !== 'open' || $item->status !== 'resolved'
                || $item->resolution_code === null || $item->resolution_notes === null
                || $item->resolution_evidence_sha256 === null || $item->resolved_by === null
                || $item->resolved_at === null) {
                throw new LogicException('Invalid PV reconciliation discrepancy resolution.');
            }
        });
        static::deleting(fn () => throw new LogicException('PV reconciliation items are append-only.'));
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PvReconciliationRun::class, 'reconciliation_run_id');
    }
}
