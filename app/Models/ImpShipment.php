<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class ImpShipment extends Model
{
    protected $table = 'regulated_imp_shipments';

    protected $hidden = [
        'dispatch_evidence', 'receipt_evidence', 'temperature_evidence',
        'quarantine_decision_evidence',
    ];

    protected $fillable = [
        'uuid', 'study_id', 'imp_batch_id', 'destination_site_id', 'shipment_number',
        'origin_depot', 'quantity', 'status', 'dispatch_evidence', 'dispatch_sha256',
        'dispatched_by', 'dispatched_at', 'receipt_evidence', 'receipt_sha256',
        'received_by', 'received_at', 'temperature_excursion', 'temperature_evidence',
        'temperature_sha256', 'quarantine_decided_by', 'quarantine_decided_at',
        'quarantine_decision_evidence', 'quarantine_decision_sha256',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer', 'dispatch_evidence' => 'encrypted:array',
            'receipt_evidence' => 'encrypted:array', 'temperature_excursion' => 'boolean',
            'temperature_evidence' => 'encrypted:array', 'quarantine_decision_evidence' => 'encrypted:array',
            'dispatched_at' => 'datetime', 'received_at' => 'datetime', 'quarantine_decided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $shipment): void {
            if ($shipment->isDirty([
                'study_id', 'imp_batch_id', 'destination_site_id', 'shipment_number',
                'origin_depot', 'quantity', 'dispatch_evidence', 'dispatch_sha256',
                'dispatched_by', 'dispatched_at',
            ])) {
                throw new LogicException('IMP shipment dispatch evidence is immutable.');
            }
            $from = (string) $shipment->getOriginal('status');
            if ($from === 'dispatched' && (! in_array($shipment->status, ['received', 'quarantined'], true)
                || $shipment->received_by === null || $shipment->received_at === null
                || $shipment->received_by === $shipment->dispatched_by
                || $shipment->receipt_evidence === null || $shipment->receipt_sha256 === null
                || $shipment->temperature_excursion === null)) {
                throw new LogicException('Shipment receipt requires independent receipt and temperature evidence.');
            }
            if ($from === 'quarantined' && (! in_array($shipment->status, ['released', 'rejected'], true)
                || $shipment->quarantine_decided_by === null || $shipment->quarantine_decided_at === null
                || in_array($shipment->quarantine_decided_by, [$shipment->dispatched_by, $shipment->received_by], true)
                || $shipment->quarantine_decision_evidence === null || $shipment->quarantine_decision_sha256 === null)) {
                throw new LogicException('Quarantine resolution requires independent evidence.');
            }
            if (! in_array($from, ['dispatched', 'quarantined'], true)) {
                throw new LogicException('Terminal IMP shipments are immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('IMP shipments are append-only.'));
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImpBatch::class, 'imp_batch_id');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(StudySite::class, 'destination_site_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ImpSupplyEvent::class, 'imp_shipment_id')->orderBy('sequence');
    }
}
