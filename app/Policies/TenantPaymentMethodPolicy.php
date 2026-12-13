<?php

namespace App\Policies;

use App\Models\TenantPaymentMethod;
use App\Models\TenantUser;
use App\Support\TenantContext;
use Spatie\Permission\Models\Permission;

/**
 * Bank details decide where customers send money, so changing them needs `manage settings`,
 * the same as the online payment gateways.
 */
class TenantPaymentMethodPolicy
{
    public function viewAny(TenantUser $user): bool
    {
        return $this->canManage($user);
    }

    public function view(TenantUser $user, TenantPaymentMethod $method): bool
    {
        return $this->sameTenant($user, $method);
    }

    public function create(TenantUser $user): bool
    {
        return $this->canManage($user);
    }

    public function update(TenantUser $user, TenantPaymentMethod $method): bool
    {
        return $this->sameTenant($user, $method);
    }

    public function delete(TenantUser $user, TenantPaymentMethod $method): bool
    {
        return $this->sameTenant($user, $method);
    }

    private function sameTenant(TenantUser $user, TenantPaymentMethod $method): bool
    {
        return $method->tenant_id === $user->tenant_id && $this->canManage($user);
    }

    private function canManage(TenantUser $user): bool
    {
        app(TenantContext::class)->set($user->tenant);

        if (! Permission::query()->where('name', 'manage settings')->where('guard_name', 'tenant')->exists()) {
            return $user->hasRole('Tenant Owner');
        }

        return $user->hasPermissionTo('manage settings');
    }
}
