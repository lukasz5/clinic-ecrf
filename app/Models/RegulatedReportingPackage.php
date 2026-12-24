<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class RegulatedReportingPackage extends Model
{
    protected $hidden = ['source_hashes', 'counts_snapshot', 'listing_snapshot'];

    protected $fillable = [
        'uuid', 'study_id', 'package_type', 'reporting_period_from', 'reporting_period_to',
        'data_cutoff_at', 'source_hashes', 'counts_snapshot', 'listing_snapshot',
        'snapshot_sha256', 'status', 'prepared_by', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'reporting_period_from' => 'date', 'reporting_period_to' => 'date',
            'data_cutoff_at' => 'datetime', 'source_hashes' => 'encrypted:array',
            'counts_snapshot' => 'encrypted:array', 'listing_snapshot' => 'encrypted:array',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $package): void {
            if ($package->isDirty([
                'study_id', 'package_type', 'reporting_period_from', 'reporting_period_to',
                'data_cutoff_at', 'source_hashes', 'counts_snapshot', 'listing_snapshot',
                'snapshot_sha256', 'prepared_by',
            ]) || $package->getOriginal('status') !== 'draft' || $package->status !== 'approved'
                || $package->approved_by === null || $package->approved_at === null
                || $package->approved_by === $package->prepared_by) {
                throw new LogicException('Reporting package requires immutable evidence and independent approval.');
            }
        });
        static::deleting(fn () => throw new LogicException('Reporting packages are append-only.'));
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
