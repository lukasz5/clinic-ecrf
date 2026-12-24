<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InboundClinicalMessage extends Model
{
    protected $fillable = [
        'uuid', 'clinical_integration_id', 'nonce', 'external_message_id',
        'transport', 'fhir_resource_type', 'message_type', 'declared_profile',
        'status', 'validation_status', 'validation_errors', 'payload_sha256',
        'canonical_sha256', 'payload', 'normalized_payload', 'processing_error',
        'received_at', 'processed_at', 'purge_after', 'payload_purged_at', 'legal_hold',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array', 'normalized_payload' => 'encrypted:array',
            'validation_errors' => 'encrypted:array', 'processing_error' => 'encrypted',
            'received_at' => 'datetime', 'processed_at' => 'datetime', 'purge_after' => 'datetime',
            'payload_purged_at' => 'datetime', 'legal_hold' => 'boolean',
        ];
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(ClinicalIntegration::class, 'clinical_integration_id');
    }

    public function reconciliations(): HasMany
    {
        return $this->hasMany(ClinicalReconciliationItem::class);
    }
}
