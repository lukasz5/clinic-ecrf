<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClinicalIntegration extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'study_id', 'study_site_id', 'name', 'type', 'key_id',
        'shared_secret', 'status', 'allowed_resource_types', 'mapping_rules', 'last_received_at',
    ];

    protected function casts(): array
    {
        return [
            'shared_secret' => 'encrypted', 'allowed_resource_types' => 'array',
            'mapping_rules' => 'array', 'last_received_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(InboundClinicalMessage::class);
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(ClinicalMappingVersion::class);
    }

    public function reconciliations(): HasMany
    {
        return $this->hasMany(ClinicalReconciliationItem::class);
    }

    public function participantEvidence(): HasMany
    {
        return $this->hasMany(ParticipantEvidenceEnvelope::class);
    }
}
