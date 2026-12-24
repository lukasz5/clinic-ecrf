<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PersonalDataIncidentEvent extends Model
{
    use AppendOnlyRegulatedEvidence;

    public $timestamps = false;

    protected $fillable = [
        'uuid', 'personal_data_incident_id', 'tenant_id', 'study_id', 'sequence',
        'event_type', 'source', 'actor_user_id', 'evidence', 'evidence_sha256',
        'occurred_at', 'previous_hash', 'event_hash', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'evidence' => 'encrypted:array',
            'occurred_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(PersonalDataIncident::class, 'personal_data_incident_id');
    }

    public function outbox(): HasOne
    {
        return $this->hasOne(PrivacyHostOutbox::class);
    }
}
