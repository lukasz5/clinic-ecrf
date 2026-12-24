<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;

class RegulatedMdrCapaEffectivenessReview extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $fillable = [
        'uuid', 'capa_id', 'study_id', 'sequence', 'outcome', 'evidence',
        'payload_sha256', 'reviewed_by', 'reviewed_at',
    ];

    protected $hidden = ['evidence'];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'evidence' => 'encrypted', 'reviewed_at' => 'datetime'];
    }
}
