<?php

use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Services\TenantOnboarding;
use App\Support\TenantContext;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('onboarding creates an isolated tenant owner and trial subscription', function () {
    $plan = SubscriptionPlan::query()->create([
        'name' => 'Growth',
        'price' => 10000,
        'billing_cycle' => 'monthly',
    ]);

    $company = Company::factory()->create();

    $tenant = app(TenantOnboarding::class)->create(
        $company,
        [
            'name' => 'New Travel Agency',
            'slug' => 'new-travel-agency',
            'contact_email' => 'billing@new-travel.test',
        ],
        [
            'name' => 'Agency Owner',
            'email' => 'owner@new-travel.test',
            'password' => 'password',
        ],
        $plan,
    );

    $owner = TenantUser::query()
        ->withoutGlobalScopes()
        ->where('tenant_id', $tenant->getKey())
        ->firstOrFail();
    app(TenantContext::class)->set($tenant);

    expect($owner->hasRole('Tenant Owner'))->toBeTrue()
        ->and($owner)->toBeInstanceOf(Authorizable::class)
        ->and(CompanySubscription::query()->where('company_id', $company->getKey())->where('plan_id', $plan->getKey())->exists())->toBeTrue()
        ->and(app(TenantContext::class)->id())->toBe($tenant->getKey());

    app(TenantContext::class)->clear();
});

test('onboarding rolls back when the tenant slug already exists', function () {
    $tenant = Tenant::factory()->create([
        'name' => 'Existing Agency',
        'slug' => 'existing-agency',
    ]);

    $plan = SubscriptionPlan::query()->create(['name' => 'Starter']);

    expect(fn () => app(TenantOnboarding::class)->create(
        Company::factory()->create(),
        ['name' => 'Duplicate Agency', 'slug' => 'existing-agency'],
        ['name' => 'Duplicate Owner', 'email' => 'owner@example.test', 'password' => 'password'],
        $plan,
    ))->toThrow(QueryException::class);

    expect(TenantUser::query()->withoutGlobalScopes()->where('email', 'owner@example.test')->exists())->toBeFalse();
});

test('the tenant gets its own copy of the company logo, so replacing one keeps the other', function () {
    Storage::fake('public');
    Storage::disk('public')->put('company-logos/logo.png', 'image');
    $company = Company::factory()->create(['logo' => 'company-logos/logo.png']);

    $tenant = app(TenantOnboarding::class)->create($company, ['name' => 'Northwind', 'slug' => 'northwind'], null, null);

    expect($tenant->logo)->toStartWith('tenant-logos/');

    $company->update(['logo' => null]);

    Storage::disk('public')->assertMissing('company-logos/logo.png');
    Storage::disk('public')->assertExists($tenant->logo);
});

test('a company can only have one tenant', function () {
    $tenant = Tenant::factory()->create();

    expect(fn () => Tenant::factory()->create(['company_id' => $tenant->company_id]))->toThrow(QueryException::class);
});
