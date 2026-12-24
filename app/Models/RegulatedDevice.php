<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegulatedDevice extends Model
{
    protected $table = 'regulated_devices';

    protected $fillable = ['uuid', 'study_id', 'study_site_id', 'device_identifier', 'udi_di', 'name', 'model', 'version', 'manufacturer', 'risk_class', 'status', 'registered_by'];

    public function site(): BelongsTo
    {
        return $this->belongsTo(StudySite::class, 'study_site_id');
    }
}
