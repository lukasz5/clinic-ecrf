<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RtmsKit extends Model
{
    protected $table = 'regulated_rtms_kits';

    protected $hidden = ['treatment_arm'];

    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'imp_batch_id', 'imp_shipment_id',
        'supply_binding_sha256', 'kit_code', 'blinded_label', 'treatment_arm',
        'lot_number', 'expires_at', 'status',
    ];

    protected function casts(): array
    {
        return ['treatment_arm' => 'encrypted', 'expires_at' => 'date'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $kit): void {
            if ($kit->isDirty([
                'study_id', 'study_site_id', 'imp_batch_id', 'imp_shipment_id',
                'supply_binding_sha256', 'kit_code', 'blinded_label', 'treatment_arm',
                'lot_number', 'expires_at',
            ])) {
                throw new LogicException('RTSM kit definition is immutable.');
            }
            $allowed = [
                'available' => ['dispensed', 'destroyed'],
                'dispensed' => ['returned'],
                'returned' => ['destroyed'],
            ];
            if (! in_array($kit->status, $allowed[(string) $kit->getOriginal('status')] ?? [], true)) {
                throw new LogicException('Invalid RTSM kit lifecycle transition.');
            }
        });
        static::deleting(fn () => throw new LogicException('RTSM kit evidence is append-only.'));
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImpBatch::class, 'imp_batch_id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(ImpShipment::class, 'imp_shipment_id');
    }
}
