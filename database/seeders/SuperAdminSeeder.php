<?php

namespace Database\Seeders;

use App\Models\SuperAdmin;
use Illuminate\Database\Seeder;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Makes sure the Admin Portal has a Super Admin. An existing account is never changed: once any
 * Super Admin exists no other is created, so a changed email or password survives every deployment.
 */
class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = config('platform.super_admin.email');
        $password = config('platform.super_admin.password');
        $isDevelopment = app()->environment(['local', 'testing']);

        if ($isDevelopment) {
            $email = $email ?: 'admin@example.com';
            $password = $password ?: 'password';
        }

        $admin = filled($email) ? SuperAdmin::query()->where('email', $email)->first() : null;

        if ($admin === null) {
            if (SuperAdmin::query()->exists()) {
                return;
            }

            if (blank($email) || blank($password)) {
                throw new RuntimeException('No Super Admin exists yet: set SUPER_ADMIN_EMAIL and SUPER_ADMIN_PASSWORD in .env, then run db:seed again.');
            }

            $admin = SuperAdmin::query()->create([
                'name' => config('platform.super_admin.name') ?: 'Platform Admin',
                'email' => $email,
                'password' => $password,
                'status' => 'active',
            ]);
        }

        // Super admins use the fixed sentinel team id (0) — see ResolvePlatformTeam.
        $teamId = app(PermissionRegistrar::class)->getPermissionsTeamId();
        app(PermissionRegistrar::class)->setPermissionsTeamId(0);
        $admin->assignRole(Role::findOrCreate('Super Admin', 'super_admin'));
        app(PermissionRegistrar::class)->setPermissionsTeamId($teamId);
    }
}
