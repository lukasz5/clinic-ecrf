<?php

namespace App\Models;

use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    protected $fillable = ['uuid', 'name', 'slug', 'status', 'platform_organization_id', 'settings'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function studies(): HasMany
    {
        return $this->hasMany(Study::class);
    }

    public function userInvitations(): HasMany
    {
        return $this->hasMany(UserInvitation::class);
    }
}
