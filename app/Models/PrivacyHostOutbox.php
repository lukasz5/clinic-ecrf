<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PrivacyHostOutbox extends Model
{
    protected $table = 'privacy_host_outbox';

    protected $fillable = [
        'uuid', 'privacy_request_id', 'privacy_request_event_id',
        'personal_data_incident_id', 'personal_data_incident_event_id',
        'source_event_hash', 'idempotency_key', 'payload', 'payload_sha256', 'status', 'attempts',
        'max_attempts', 'available_at', 'claimed_at', 'lease_expires_at',
        'claim_token_sha256', 'last_error', 'ack_nonce', 'ack_body_sha256',
        'ack_signature_sha256', 'ack_receipt', 'acknowledged_at', 'dead_lettered_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'ack_receipt' => 'encrypted:array',
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'available_at' => 'immutable_datetime',
            'claimed_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime',
            'acknowledged_at' => 'immutable_datetime',
            'dead_lettered_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('Privacy outbox evidence cannot be deleted.'));
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(PersonalDataIncident::class, 'personal_data_incident_id');
    }

    public function privacyRequest(): BelongsTo
    {
        return $this->belongsTo(PrivacyRequest::class);
    }

    public function privacyRequestEvent(): BelongsTo
    {
        return $this->belongsTo(PrivacyRequestEvent::class);
    }

    public function incidentEvent(): BelongsTo
    {
        return $this->belongsTo(PersonalDataIncidentEvent::class, 'personal_data_incident_event_id');
    }
}
