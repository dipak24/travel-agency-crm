<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Services\Mail\EmailTemplates;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Gives a company its tenant: the login and public site it uses the CRM through.
 */
class TenantOnboarding
{
    /**
     * @param  array<string, mixed>  $tenantData  Without a logo, the tenant gets a copy of the company's.
     * @param  ?array{name: string, email: string}  $ownerData  Null while the dashboard is off.
     * @param  ?SubscriptionPlan  $plan  Null when the company already has its CRM plan.
     */
    public function create(Company $company, array $tenantData, ?array $ownerData, ?SubscriptionPlan $plan): Tenant
    {
        return DB::transaction(function () use ($company, $tenantData, $ownerData, $plan): Tenant {
            $tenant = Tenant::query()->create([
                ...$tenantData,
                'company_id' => $company->getKey(),
                'logo' => $tenantData['logo'] ?? $this->copyLogo($company),
            ]);

            // Default roles and their permissions, so the owner doesn't sign in to an empty panel.
            app(TenantContext::class)->wrap($tenant, function () use ($tenant): void {
                app(RoleProvisioner::class)->provisionTenant($tenant);
                app(EmailTemplates::class)->seedTenantTemplates($tenant);
            });

            if ($ownerData !== null) {
                $this->createOwner($tenant, $ownerData);
            }

            if ($plan !== null) {
                CompanySubscription::query()->create([
                    'company_id' => $company->getKey(),
                    'plan_id' => $plan->getKey(),
                    'status' => $tenant->status === 'active' ? 'active' : 'trialing',
                    'starts_at' => now(),
                    'next_billing_at' => SubscriptionBilling::firstBillingDate($tenant),
                ]);
            }

            return $tenant;
        });
    }

    /**
     * The owner is created without a password — they choose their own from the setup link the
     * caller emails them (see AccountSetupLinks::sendStaffLink()).
     *
     * @param  array{name: string, email: string}  $ownerData
     */
    public function createOwner(Tenant $tenant, array $ownerData): TenantUser
    {
        return app(TenantContext::class)->wrap($tenant, function () use ($ownerData): TenantUser {
            $owner = TenantUser::query()->create([...$ownerData, 'status' => 'active']);
            $owner->assignRole(Role::findOrCreate('Tenant Owner', 'tenant'));

            return $owner;
        });
    }

    /**
     * A copy, not the same file: replacing either logo deletes the file it had.
     */
    private function copyLogo(Company $company): ?string
    {
        $disk = Storage::disk('public');

        if (blank($company->logo) || ! $disk->exists($company->logo)) {
            return null;
        }

        $path = 'tenant-logos/'.Str::ulid().'.'.pathinfo($company->logo, PATHINFO_EXTENSION);

        return $disk->copy($company->logo, $path) ? $path : null;
    }
}
