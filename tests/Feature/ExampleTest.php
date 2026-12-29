<?php

use App\Models\Customer;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the root URL opens the admin panel on the platform and the portal on an agency subdomain', function () {
    $tenant = Tenant::factory()->create(['name' => 'Travel Agency', 'slug' => 'travel-agency']);

    $this->get('/')->assertRedirect('/admin');
    $this->get(portalUrl($tenant, '/'))->assertRedirectContains('/portal');
});

test('tenant and customer panels expose dedicated login pages', function () {
    $tenant = Tenant::factory()->create(['name' => 'Travel Agency', 'slug' => 'travel-agency']);

    $this->get(portalUrl($tenant, '/tenant/login'))->assertSuccessful();
    $this->get(portalUrl($tenant, '/portal/login'))->assertSuccessful();
});

test('each guard accepts valid credentials and rejects invalid credentials', function () {
    $tenant = Tenant::factory()->create(['name' => 'Travel Agency', 'slug' => 'travel-agency']);

    SuperAdmin::query()->create([
        'name' => 'Platform Admin',
        'email' => 'admin@example.com',
        'password' => 'password',
        'status' => 'active',
    ]);

    app(TenantContext::class)->set($tenant);

    TenantUser::query()->create([
        'name' => 'Travel Staff',
        'email' => 'staff@example.com',
        'password' => 'password',
        'status' => 'active',
    ]);

    Customer::query()->create([
        'full_name' => 'Traveler',
        'email' => 'customer@example.com',
        'password' => 'password',
    ]);

    expect(auth('super_admin')->attempt(['email' => 'admin@example.com', 'password' => 'password']))->toBeTrue()
        ->and(auth('super_admin')->attempt(['email' => 'admin@example.com', 'password' => 'wrong']))->toBeFalse()
        ->and(auth('tenant')->attempt(['email' => 'staff@example.com', 'password' => 'password']))->toBeTrue()
        ->and(auth('tenant')->attempt(['email' => 'staff@example.com', 'password' => 'wrong']))->toBeFalse()
        ->and(auth('customer')->attempt(['email' => 'customer@example.com', 'password' => 'password']))->toBeTrue()
        ->and(auth('customer')->attempt(['email' => 'customer@example.com', 'password' => 'wrong']))->toBeFalse();
});

test('authenticated users reach only their own panel dashboard', function () {
    $tenant = Tenant::factory()->create(['name' => 'Travel Agency', 'slug' => 'travel-agency']);
    $superAdmin = SuperAdmin::query()->create([
        'name' => 'Platform Admin',
        'email' => 'admin@example.com',
        'password' => 'password',
        'status' => 'active',
    ]);

    app(TenantContext::class)->set($tenant);
    $tenantUser = TenantUser::query()->create([
        'name' => 'Travel Staff',
        'email' => 'staff@example.com',
        'password' => 'password',
        'status' => 'active',
    ]);
    $customer = Customer::query()->create([
        'full_name' => 'Traveler',
        'email' => 'customer@example.com',
        'password' => 'password',
    ]);

    $this->actingAs($superAdmin, 'super_admin')->get('/admin')->assertSuccessful();
    $this->actingAsStaff($tenantUser)->get('/tenant')->assertSuccessful();
    $this->actingAs($customer, 'customer')->get(portalUrl($tenant))->assertSuccessful();
});
