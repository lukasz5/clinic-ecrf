<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RegulatedSpecimen extends Model
{
    protected $table = 'regulated_specimens';

    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'execution_release_id', 'parent_specimen_id', 'subject_id',
        'accession_number', 'specimen_type', 'container_type', 'additive', 'initial_volume',
        'volume_balance', 'volume_unit', 'collected_at', 'status', 'custody_hash',
        'volume_sequence', 'volume_hash', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'initial_volume' => 'decimal:4',
            'volume_balance' => 'decimal:4',
            'volume_sequence' => 'integer',
            'collected_at' => 'datetime',
        ];
    }

    public function custodyEvents(): HasMany
    {
        return $this->hasMany(SpecimenCustodyEvent::class, 'specimen_id');
    }

    public function volumeEvents(): HasMany
    {
        return $this->hasMany(RegulatedSpecimenVolumeEvent::class, 'specimen_id');
    }

    public function aliquots(): HasMany
    {
        return $this->hasMany(self::class, 'parent_specimen_id');
    }

    public function executionRelease(): BelongsTo
    {
        return $this->belongsTo(RegulatedExecutionRelease::class, 'execution_release_id');
    }
}
