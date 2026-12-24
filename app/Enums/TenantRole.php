<?php

namespace App\Enums;

enum TenantRole: string
{
    case PlatformAdmin = 'platform_admin';
    case TenantAdmin = 'tenant_admin';
    case Member = 'member';

    public function canAdministerTenant(): bool
    {
        return $this === self::PlatformAdmin || $this === self::TenantAdmin;
    }
}
