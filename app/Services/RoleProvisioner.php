<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The single definition of the app's permissions and default roles, safe to apply on every
 * deployment: it only adds what is missing. Roles a tenant has edited or deleted stay that way;
 * an existing default role is only given permissions that are new to the application.
 */
class RoleProvisioner
{
    public const PLATFORM_PERMISSIONS = [
        'manage platform', 'manage tenants', 'manage billing', 'manage marketing',
        'view roles', 'create roles', 'update roles', 'delete roles',
    ];

    public const TENANT_PERMISSIONS = [
        'view customers', 'create customers', 'update customers', 'delete customers',
        'view leads', 'create leads', 'update leads', 'delete leads',
        'view staff', 'create staff', 'update staff', 'delete staff',
        'view roles', 'create roles', 'update roles', 'delete roles',
        'view bookings', 'create bookings', 'update bookings', 'delete bookings',
        'view invoices', 'create invoices', 'update invoices', 'delete invoices',
        'view catalog', 'create catalog', 'update catalog', 'delete catalog',
        'manage settings', 'manage communications', 'view audit log',
    ];

    /**
     * Default staff roles besides "Tenant Owner", which always holds every tenant permission.
     */
    public const DEFAULT_ROLES = [
        'Sales Agent' => [
            'view customers', 'create customers', 'update customers',
            'view leads', 'create leads', 'update leads',
            'view bookings', 'create bookings', 'update bookings',
            'view invoices',
        ],
        'Operations' => ['view bookings', 'update bookings', 'view invoices'],
        'Accountant' => ['view invoices', 'create invoices', 'update invoices', 'delete invoices'],
    ];

    public const PORTAL_PERMISSION = 'access portal';

    public function provisionPlatform(): void
    {
        $permissions = $this->ensurePermissions(self::PLATFORM_PERMISSIONS, 'super_admin');

        // Super admins aren't tenant-scoped, so platform roles use the fixed
        // sentinel team id (0) instead of a real tenant id — see ResolvePlatformTeam.
        Role::query()
            ->firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'super_admin', 'team_id' => 0])
            ->givePermissionTo($permissions);
    }

    /**
     * Creates any missing tenant and portal permissions.
     *
     * @return list<string> the tenant permissions that did not exist before
     */
    public function createTenantPermissions(): array
    {
        $this->ensurePermissions([self::PORTAL_PERMISSION], 'customer');

        return $this->ensurePermissions(self::TENANT_PERMISSIONS, 'tenant')
            ->filter(fn (Permission $permission): bool => $permission->wasRecentlyCreated)
            ->pluck('name')
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $newPermissions  permissions added to the application by this run
     */
    public function provisionTenant(Tenant $tenant, array $newPermissions = []): void
    {
        $permissions = Permission::query()->where('guard_name', 'tenant')->get();

        $owner = $this->role($tenant, 'Tenant Owner');
        $isNewTenant = $owner->wasRecentlyCreated;
        $owner->givePermissionTo($permissions);

        foreach (self::DEFAULT_ROLES as $name => $defaults) {
            $role = $isNewTenant
                ? $this->role($tenant, $name)
                : Role::query()->where(['name' => $name, 'guard_name' => 'tenant', 'team_id' => $tenant->getKey()])->first();

            $grant = $role?->wasRecentlyCreated ? $defaults : array_intersect($defaults, $newPermissions);

            $role?->givePermissionTo($permissions->whereIn('name', $grant));
        }

        $customer = $this->role($tenant, 'Customer', 'customer');
        $customer->givePermissionTo(Permission::query()->where('guard_name', 'customer')->where('name', self::PORTAL_PERMISSION)->get());
    }

    public function forgetCachedPermissions(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function role(Tenant $tenant, string $name, string $guard = 'tenant'): Role
    {
        return Role::query()->firstOrCreate(['name' => $name, 'guard_name' => $guard, 'team_id' => $tenant->getKey()]);
    }

    /**
     * @param  list<string>  $names
     * @return Collection<int, Permission>
     */
    private function ensurePermissions(array $names, string $guard): Collection
    {
        $permissions = collect($names)->map(
            fn (string $name): Permission => Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => $guard]),
        );

        // Seeders may run without model events, so the permission cache does not clear itself.
        $this->forgetCachedPermissions();

        return $permissions;
    }
}
