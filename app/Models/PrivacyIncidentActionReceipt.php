<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PrivacyIncidentActionReceipt extends Model
{
    protected $fillable = [
        'uuid', 'personal_data_incident_id', 'external_action_id', 'action',
        'action_sha256', 'state', 'result_personal_data_incident_event_id',
        'result_incident_status', 'result_payload', 'result_sha256', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'result_payload' => 'array',
            'completed_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $receipt): void {
            if ($receipt->getOriginal('state') === 'completed') {
                throw new LogicException('Completed incident action receipts are immutable.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('Incident action receipts are append-preserved.'));
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(PersonalDataIncident::class, 'personal_data_incident_id');
    }

    public function resultEvent(): BelongsTo
    {
        return $this->belongsTo(PersonalDataIncidentEvent::class, 'result_personal_data_incident_event_id');
    }
}
