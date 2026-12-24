<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyRegulatedEvidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImpProduct extends Model
{
    use AppendOnlyRegulatedEvidence;

    protected $table = 'regulated_imp_products';

    protected $hidden = ['treatment_arm', 'description'];

    protected $fillable = [
        'uuid', 'study_id', 'product_code', 'blinded_name', 'treatment_arm',
        'description', 'status', 'created_by',
    ];

    protected function casts(): array
    {
        return ['treatment_arm' => 'encrypted', 'description' => 'encrypted'];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
