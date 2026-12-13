<?php

use App\Filament\Resources\ActivityLogResource\Pages\ListActivityLogs;
use App\Models\Activity;
use App\Models\EmailCampaign;
use App\Models\PlatformMailSetting;
use App\Models\SubscriptionPlan;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\TenantInvoice;
use App\Models\TenantUser;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function platformAuditAdmin(): SuperAdmin
{
    return SuperAdmin::query()->where('email', 'admin@example.com')->firstOrFail();
}

function platformAuditEntry(string $subjectType, int $subjectId, string $event): Activity
{
    return Activity::query()
        ->where('subject_type', $subjectType)
        ->where('subject_id', $subjectId)
        ->where('event', $event)
        ->latest('id')
        ->firstOrFail();
}

test('a change a super admin makes to a plan shows up in the admin audit log', function () {
    $this->seed();
    $admin = platformAuditAdmin();
    $plan = SubscriptionPlan::query()->create(['name' => 'Starter', 'price' => 1000, 'billing_cycle' => 'monthly'])->fresh();
    $this->actingAs($admin, 'super_admin');

    $plan->update(['price' => 2500]);

    $entry = platformAuditEntry(SubscriptionPlan::class, $plan->id, 'updated');
    expect($entry->tenant_id)->toBeNull()
        ->and($entry->causer_id)->toBe($admin->id)
        ->and($entry->attribute_changes['attributes'])->toBe(['price' => 2500]);

    Filament::setCurrentPanel('admin');
    Livewire::actingAs($admin, 'super_admin')->test(ListActivityLogs::class)->assertCanSeeTableRecords([$entry]);
});

test('platform billing is logged for the platform only, never in the tenant audit log', function () {
    $tenant = Tenant::query()->create(['name' => 'Northwind', 'slug' => 'northwind']);

    $invoice = app(TenantContext::class)->wrap($tenant, fn (): TenantInvoice => TenantInvoice::query()->create([
        'tenant_id' => $tenant->id, 'status' => 'draft', 'currency' => 'USD', 'total' => 5000,
    ]));

    expect(platformAuditEntry(TenantInvoice::class, $invoice->id, 'created')->tenant_id)->toBeNull();
});

test('a tenant staff change to their own business settings stays in the tenant audit log', function () {
    $tenant = Tenant::query()->create(['name' => 'Northwind', 'slug' => 'northwind']);

    app(TenantContext::class)->wrap($tenant, function () use ($tenant): void {
        auth('tenant')->setUser(TenantUser::factory()->create(['tenant_id' => $tenant->id]));
        $tenant->update(['billing_email' => 'accounts@northwind.test']);
    });

    expect(platformAuditEntry(Tenant::class, $tenant->id, 'updated')->tenant_id)->toBe($tenant->id);
});

test('secrets are never written to the audit log, but changing one is recorded', function () {
    $setting = PlatformMailSetting::query()->create(['enabled' => true, 'credentials' => ['password' => 'first-secret']]);

    $setting->update(['credentials' => ['password' => 'second-secret']]);

    $entries = Activity::query()->where('subject_type', PlatformMailSetting::class)->get();
    expect($entries->toJson())->not->toContain('first-secret')->not->toContain('second-secret')
        ->and($entries->pluck('description'))->toContain('Changed credentials');
});

test('a tenant mailing campaign is not platform activity', function () {
    $tenant = Tenant::query()->create(['name' => 'Northwind', 'slug' => 'northwind']);

    EmailCampaign::query()->create([
        'owner_type' => EmailCampaign::OWNER_TENANT, 'tenant_id' => $tenant->id,
        'name' => 'Spring offers', 'audience_type' => 'customers', 'status' => 'draft',
    ]);

    expect(Activity::query()->where('subject_type', EmailCampaign::class)->exists())->toBeFalse();
});

test('a super admin signing in is recorded', function () {
    $this->seed();
    $admin = platformAuditAdmin();

    event(new Login('super_admin', $admin, false));

    expect(platformAuditEntry(SuperAdmin::class, $admin->id, 'login')->tenant_id)->toBeNull();
});
