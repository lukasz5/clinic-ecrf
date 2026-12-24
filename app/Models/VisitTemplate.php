<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VisitTemplate extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'code', 'name', 'sequence', 'day_offset',
        'window_before_days', 'window_after_days', 'required', 'repeating', 'active', 'created_by',
    ];

    protected function casts(): array
    {
        return ['required' => 'boolean', 'repeating' => 'boolean', 'active' => 'boolean'];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function forms(): BelongsToMany
    {
        return $this->belongsToMany(CrfForm::class, 'visit_template_forms')
            ->withPivot(['required', 'display_order'])
            ->orderByPivot('display_order');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(SubjectVisit::class);
    }
}
