<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class RegulatoryNotification extends Model
{
    protected $table = 'regulated_ctis_notifications';

    protected $hidden = ['summary', 'deadline_policy_snapshot', 'package_payload'];

    protected $fillable = [
        'uuid', 'study_id', 'reference_number', 'notification_type', 'summary',
        'clock_started_at', 'deadline_at', 'deadline_policy_version', 'deadline_policy_snapshot',
        'owner_id', 'status', 'package_payload', 'package_sha256', 'package_prepared_by',
        'package_prepared_at', 'approved_by', 'approved_at', 'accepted_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'summary' => 'encrypted',
            'deadline_policy_snapshot' => 'encrypted:array',
            'package_payload' => 'encrypted:array',
            'clock_started_at' => 'datetime',
            'deadline_at' => 'datetime',
            'package_prepared_at' => 'datetime',
            'approved_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $notification): void {
            if ($notification->status !== 'open'
                || $notification->package_payload !== null
                || $notification->package_sha256 !== null
                || $notification->package_prepared_by !== null
                || $notification->package_prepared_at !== null
                || $notification->approved_by !== null
                || $notification->approved_at !== null
                || $notification->accepted_at !== null) {
                throw new LogicException('A CTIS companion must start as an open notification without submission evidence.');
            }
        });

        static::updating(function (self $notification): void {
            if ($notification->isDirty([
                'study_id', 'reference_number', 'notification_type', 'summary', 'clock_started_at',
                'deadline_at', 'deadline_policy_version', 'deadline_policy_snapshot', 'owner_id', 'created_by',
            ])) {
                throw new LogicException('CTIS companion definition and deadline policy snapshot are immutable.');
            }

            $original = (string) $notification->getOriginal('status');
            if ($original === 'open') {
                if ($notification->status !== 'prepared'
                    || $notification->package_payload === null
                    || $notification->package_sha256 === null
                    || $notification->package_prepared_by === null
                    || $notification->package_prepared_at === null
                    || $notification->approved_by !== null
                    || $notification->approved_at !== null
                    || $notification->accepted_at !== null) {
                    throw new LogicException('An open CTIS companion may only transition to prepared.');
                }

                return;
            }

            if ($original === 'prepared') {
                if ($notification->status !== 'approved'
                    || $notification->isDirty(['package_payload', 'package_sha256', 'package_prepared_by', 'package_prepared_at'])
                    || $notification->approved_by === null
                    || $notification->approved_at === null
                    || $notification->approved_by === $notification->package_prepared_by
                    || $notification->accepted_at !== null) {
                    throw new LogicException('A prepared CTIS companion requires independent approval of the immutable package.');
                }

                return;
            }

            if ($original === 'approved') {
                if ($notification->status !== 'accepted'
                    || $notification->isDirty([
                        'package_payload', 'package_sha256', 'package_prepared_by', 'package_prepared_at',
                        'approved_by', 'approved_at',
                    ])
                    || $notification->accepted_at === null
                    || ! $notification->receipt()->exists()) {
                    throw new LogicException('An accepted CTIS companion requires an immutable manual submission receipt.');
                }

                return;
            }

            throw new LogicException('Accepted CTIS companion notifications are immutable.');
        });

        static::deleting(fn () => throw new LogicException('CTIS companion notifications are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function clockEvents(): HasMany
    {
        return $this->hasMany(RegulatoryClockEvent::class, 'notification_id');
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(RegulatorySubmissionReceipt::class, 'notification_id');
    }
}
