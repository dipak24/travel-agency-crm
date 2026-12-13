<?php

namespace Database\Seeders;

use App\Enums\CustomerStatus;
use App\Models\Country;
use App\Models\Customer;
use App\Models\SubscriptionPlan;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Support\TenantContext;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    private const PRODUCTION_ADMIN_EMAIL = 'taruka24@gmail.com';

    private const PRODUCTION_ADMIN_PASSWORD = '@T@ruk@2442#25';

    /**
     * Seed the application's database. Production gets reference data and its Super Admin only;
     * the demo agency and its `password` logins are for local development and tests.
     */
    public function run(): void
    {
        $this->call(CountrySeeder::class);

        if (app()->isProduction()) {
            // firstOrCreate: seeding again must not reset a password that was changed since.
            $admin = SuperAdmin::query()->firstOrCreate(
                ['email' => self::PRODUCTION_ADMIN_EMAIL],
                ['name' => 'Platform Admin', 'password' => self::PRODUCTION_ADMIN_PASSWORD, 'status' => 'active'],
            );

            $this->call([PermissionSeeder::class, EmailTemplateSeeder::class]);
        } else {
            $admin = SuperAdmin::query()->updateOrCreate(
                ['email' => 'admin@example.com'],
                ['name' => 'Platform Admin', 'password' => 'password', 'status' => 'active'],
            );

            $this->seedDemoAgency();
        }

        // Super admins use the fixed sentinel team id (0) — see ResolvePlatformTeam.
        app(PermissionRegistrar::class)->setPermissionsTeamId(0);
        $admin->assignRole(Role::findOrCreate('Super Admin', 'super_admin'));
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    }

    private function seedDemoAgency(): void
    {
        // A soft-deleted tenant still holds its unique slug, so it has to be found and restored.
        $tenant = Tenant::query()->withTrashed()->updateOrCreate(
            ['slug' => 'demo-travel'],
            ['name' => 'Demo Travel Agency', 'billing_email' => 'billing@example.com'],
        );

        if ($tenant->trashed()) {
            $tenant->restore();
        }

        $staff = TenantUser::query()->withoutGlobalScopes()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'email' => 'staff@example.com'],
            ['name' => 'Demo Staff', 'password' => 'password', 'status' => 'active'],
        );

        $plan = SubscriptionPlan::query()->updateOrCreate(
            ['name' => 'Starter'],
            ['price' => 0, 'billing_cycle' => 'monthly', 'feature_limits' => ['max_staff' => 5]],
        );

        app(TenantContext::class)->set($tenant);
        $staff->assignRole(Role::findOrCreate('Tenant Owner', 'tenant'));

        $customer = Customer::query()->withoutGlobalScopes()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'email' => 'customer@example.com'],
            [
                'full_name' => 'Demo Customer',
                'password' => 'password',
                'mobile_dial_code' => '+977',
                'mobile_number' => '9800000100',
                'type' => 'individual',
                'date_of_birth' => '1990-04-14',
                'nationality_id' => Country::query()->where('iso2', 'NP')->value('id'),
                'country_of_residence_id' => Country::query()->where('iso2', 'NP')->value('id'),
            ],
        );
        $customer->forceFill(['status' => CustomerStatus::Active, 'email_verified_at' => $customer->email_verified_at ?? now()])->save();

        TenantSubscription::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'plan_id' => $plan->id],
            ['status' => 'trialing', 'starts_at' => now()],
        );
        app(TenantContext::class)->clear();

        $this->call([PermissionSeeder::class, EmailTemplateSeeder::class, DemoCatalogSeeder::class]);

        // Bookings, invoices, leads, etc. are for clicking around locally; tests build their own.
        if (! app()->runningUnitTests()) {
            $this->call([DemoOperationsSeeder::class, HblUatPaymentGatewaySeeder::class]);
        }
    }
}
