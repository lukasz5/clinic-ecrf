<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RegulatedAnalyzer extends Model
{
    protected $table = 'regulated_analyzers';

    protected $fillable = ['uuid', 'study_id', 'study_site_id', 'analyzer_identifier', 'manufacturer', 'model', 'software_version', 'last_calibrated_at', 'calibration_evidence_sha256', 'status'];

    protected function casts(): array
    {
        return ['last_calibrated_at' => 'datetime'];
    }
}
