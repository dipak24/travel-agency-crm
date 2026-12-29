<?php

use App\Models\PublicLeadPage;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Services\Auth\TenantImpersonation;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('dashboard access and the public site are switched separately', function (bool $dashboard, bool $publicSite) {
    $this->seed();
    $tenant = Tenant::query()->where('slug', 'demo-travel')->firstOrFail();
    $tenant->update(['dashboard_enabled' => $dashboard, 'public_site_enabled' => $publicSite]);
    app(TenantContext::class)->wrap($tenant, fn () => PublicLeadPage::query()->updateOrCreate([], [
        'is_active' => true, 'booking_settings' => PublicLeadPage::BOOKING_DEFAULTS,
    ]));
    $staff = TenantUser::query()->withoutGlobalScopes()->where('email', 'staff@example.com')->firstOrFail();

    $this->get(portalUrl($tenant, '/departures'))->assertStatus($publicSite ? 200 : 404);
    $this->getJson('/api/v1/packages?tenant=demo-travel')->assertStatus($publicSite ? 200 : 404);
    $this->actingAsStaff($staff)->get('/tenant')->assertStatus($dashboard ? 200 : 403);
})->with([
    'both on' => [true, true],
    'dashboard only' => [true, false],
    'site only' => [false, true],
    'both off' => [false, false],
]);

test('nobody can impersonate staff while the dashboard is off', function () {
    $this->seed();
    Tenant::query()->where('slug', 'demo-travel')->firstOrFail()->update(['dashboard_enabled' => false]);

    app(TenantImpersonation::class)->start(
        SuperAdmin::query()->where('email', 'admin@example.com')->firstOrFail(),
        TenantUser::query()->withoutGlobalScopes()->where('email', 'staff@example.com')->firstOrFail(),
    );
})->throws(InvalidArgumentException::class);
