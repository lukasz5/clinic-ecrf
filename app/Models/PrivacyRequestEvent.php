<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrivacyRequestEvent extends Model
{
    use AppendOnlyRegulatedEvidence;

    public $timestamps = false;

    protected $fillable = [
        'uuid', 'privacy_request_id', 'tenant_id', 'study_id', 'sequence',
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

    public function privacyRequest(): BelongsTo
    {
        return $this->belongsTo(PrivacyRequest::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
