<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrfUnlockRequest extends Model
{
    protected $fillable = [
        'uuid', 'crf_form_instance_id', 'generation', 'status', 'requested_by',
        'request_reason', 'requested_at', 'decided_by', 'decision_reason',
        'decided_at', 'new_generation',
    ];

    protected function casts(): array
    {
        return [
            'generation' => 'integer',
            'new_generation' => 'integer',
            'request_reason' => 'encrypted',
            'decision_reason' => 'encrypted',
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(CrfFormInstance::class, 'crf_form_instance_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function signatureInvalidations(): HasMany
    {
        return $this->hasMany(CrfSignatureInvalidation::class);
    }
}
