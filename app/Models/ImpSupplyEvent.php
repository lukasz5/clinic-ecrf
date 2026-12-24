<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImpSupplyEvent extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $table = 'regulated_imp_supply_events';

    protected $hidden = ['evidence_payload'];

    protected $fillable = [
        'uuid', 'study_id', 'imp_shipment_id', 'sequence', 'event_type', 'quantity',
        'evidence_payload', 'previous_event_sha256', 'event_sha256', 'actor_id',
        'witnessed_by', 'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer', 'quantity' => 'decimal:3',
            'evidence_payload' => 'encrypted:array', 'occurred_at' => 'datetime',
        ];
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(ImpShipment::class, 'imp_shipment_id');
    }
}
