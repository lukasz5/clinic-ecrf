<?php

namespace App\Models;

use App\Enums\SiteStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudySite extends Model
{
    protected $fillable = [
        'uuid', 'study_id', 'code', 'name', 'country_code', 'status',
        'timezone', 'principal_investigator_id', 'contact', 'settings',
        'activation_checklist', 'activated_at', 'activated_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => SiteStatus::class,
            'contact' => 'encrypted:array',
            'settings' => 'array',
            'activation_checklist' => 'array',
            'activated_at' => 'datetime',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function principalInvestigator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'principal_investigator_id');
    }

    public function activator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }

    public function subjects(): HasMany
    {
        return $this->hasMany(Subject::class);
    }
}
