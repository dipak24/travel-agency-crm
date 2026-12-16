<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Services\RoleProvisioner;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    /**
     * Adds missing platform, tenant and portal permissions and roles. Runs on every deployment:
     * see RoleProvisioner for what it leaves untouched.
     */
    public function run(): void
    {
        $provisioner = app(RoleProvisioner::class);
        $provisioner->provisionPlatform();
        $newPermissions = $provisioner->createTenantPermissions();

        $teamId = app(PermissionRegistrar::class)->getPermissionsTeamId();

        Tenant::query()->withTrashed()->each(function (Tenant $tenant) use ($provisioner, $newPermissions): void {
            app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->getKey());
            $provisioner->provisionTenant($tenant, $newPermissions);
        });

        app(PermissionRegistrar::class)->setPermissionsTeamId($teamId);
        $provisioner->forgetCachedPermissions();
    }
}
