<?php

namespace Database\Seeders;

use App\Enums\CustomerStatus;
use App\Models\Country;
use App\Models\Customer;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Support\TenantContext;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database. Every environment gets the essential records, which are safe
     * to seed again on each deployment. The demo agency and its `password` logins are only for
     * local development and tests.
     */
    public function run(): void
    {
        $this->call([CountrySeeder::class, SuperAdminSeeder::class, PermissionSeeder::class, EmailTemplateSeeder::class]);

        if (app()->environment(['local', 'testing'])) {
            $this->seedDemoAgency();
        }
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
            ['price' => 0, 'billing_cycle' => 'monthly'],
        );

        // Creates the new agency's roles, so they exist before the demo accounts get them.
        $this->call(PermissionSeeder::class);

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

        $customer->assignRole(Role::findOrCreate('Customer', 'customer'));

        TenantSubscription::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'plan_id' => $plan->id],
            ['status' => 'trialing', 'starts_at' => now()],
        );
        app(TenantContext::class)->clear();

        $this->call([EmailTemplateSeeder::class, DemoCatalogSeeder::class]);

        // Bookings, invoices, leads, etc. are for clicking around locally; tests build their own.
        if (! app()->runningUnitTests()) {
            $this->call([DemoOperationsSeeder::class, HblUatPaymentGatewaySeeder::class]);
        }
    }
}
