<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class E2bTransmission extends Model
{
    protected $table = 'regulated_e2b_transmissions';

    protected $hidden = ['payload_xml', 'last_error', 'ack_message'];

    protected $fillable = [
        'uuid', 'study_id', 'safety_case_id', 'safety_followup_id', 'message_identifier',
        'safety_case_version_id', 'susar_snapshot_id',
        'report_type', 'receiver_identifier', 'payload_xml', 'payload_sha256', 'status', 'attempts',
        'source_snapshot_sha256', 'validation_status', 'validator_profile', 'validator_version', 'validation_report',
        'next_attempt_at', 'last_error', 'ack_code', 'ack_message', 'acknowledged_at', 'created_by',
        'approved_by', 'approved_at', 'queued_by', 'queued_at',
    ];

    protected function casts(): array
    {
        return [
            'payload_xml' => 'encrypted', 'last_error' => 'encrypted', 'ack_message' => 'encrypted',
            'validation_report' => 'encrypted:array',
            'next_attempt_at' => 'datetime', 'acknowledged_at' => 'datetime',
            'approved_at' => 'datetime', 'queued_at' => 'datetime', 'attempts' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $transmission): void {
            if ($transmission->isDirty([
                'study_id', 'safety_case_id', 'safety_followup_id', 'message_identifier',
                'safety_case_version_id', 'susar_snapshot_id', 'report_type', 'receiver_identifier',
                'payload_xml', 'payload_sha256', 'source_snapshot_sha256', 'validation_status',
                'validator_profile', 'validator_version', 'validation_report', 'created_by',
            ])) {
                throw new LogicException('E2B payload evidence is immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('E2B transmission evidence is append-only.'));
    }

    public function safetyCase(): BelongsTo
    {
        return $this->belongsTo(RegulatedSafetyCase::class, 'safety_case_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(E2bReceipt::class, 'transmission_id');
    }

    public function caseVersion(): BelongsTo
    {
        return $this->belongsTo(RegulatedSafetyCaseVersion::class, 'safety_case_version_id');
    }

    public function susarSnapshot(): BelongsTo
    {
        return $this->belongsTo(SusarSnapshot::class, 'susar_snapshot_id');
    }

    public function outboxItems(): HasMany
    {
        return $this->hasMany(E2bOutbox::class, 'transmission_id');
    }
}
