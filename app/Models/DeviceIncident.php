<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeviceIncident extends Model
{
    protected $table = 'regulated_device_incidents';

    protected $fillable = [
        'uuid', 'study_id', 'study_site_id', 'execution_release_id', 'device_id', 'subject_id', 'incident_number', 'type', 'description',
        'severity', 'serious', 'causality', 'reportability', 'occurred_at', 'awareness_at',
        'vigilance_due_at', 'deadline_policy_version', 'reported_at', 'status', 'reported_by',
    ];

    protected function casts(): array
    {
        return [
            'description' => 'encrypted', 'serious' => 'boolean', 'occurred_at' => 'datetime',
            'awareness_at' => 'datetime', 'vigilance_due_at' => 'datetime', 'reported_at' => 'datetime',
        ];
    }
}
