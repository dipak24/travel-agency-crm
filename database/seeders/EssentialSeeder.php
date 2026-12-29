<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * The records the application cannot work without, in every environment: the country list, the
 * first Super Admin, the platform/tenant/portal permissions and roles, and the email templates.
 *
 * The container entrypoint runs this on every start (local and production), right after the
 * migrations, so a deployment never needs a manual seeding step:
 *
 *     php artisan db:seed --class=EssentialSeeder --force
 *
 * Safe to run any number of times: each seeder only adds what is missing and never overwrites a
 * record somebody has changed. Add a seeder here only if it keeps that promise.
 */
class EssentialSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            CountrySeeder::class,
            SuperAdminSeeder::class,
            PermissionSeeder::class,
            EmailTemplateSeeder::class,
        ]);
    }
}
