<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;

class RegulatedLabQcResult extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $fillable = [
        'uuid', 'lab_run_id', 'study_id', 'sequence', 'control_name', 'control_lot',
        'observed_value', 'expected_min', 'expected_max', 'passed', 'occurred_at', 'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'observed_value' => 'decimal:6',
            'expected_min' => 'decimal:6',
            'expected_max' => 'decimal:6',
            'passed' => 'boolean',
            'occurred_at' => 'datetime',
        ];
    }
}
