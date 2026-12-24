<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Relations\Pivot;

class RegulatedSubmissionArtifact extends Pivot
{
    use AppendOnlyRegulatedEvidence;

    protected $table = 'regulated_submission_artifacts';

    public $incrementing = true;

    protected $fillable = [
        'submission_id', 'artifact_id', 'plan_version_id', 'study_id', 'sequence', 'purpose',
    ];
}
