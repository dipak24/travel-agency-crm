<?php

use App\Filament\Resources\SubscriptionPlanResource\Pages\EditSubscriptionPlan;
use App\Filament\Tenant\Pages\ReminderSettings;
use App\Filament\Tenant\Pages\ReviewSettings;
use App\Filament\Tenant\Resources\ActivityLogResource;
use App\Filament\Tenant\Resources\BookingWaitlistResource;
use App\Filament\Tenant\Resources\EmailCampaignResource;
use App\Filament\Tenant\Resources\EmailTemplateResource;
use App\Filament\Tenant\Resources\PackageResource\PackageFormState;
use App\Filament\Tenant\Resources\PaymentMethodResource;
use App\Filament\Tenant\Resources\RoleResource;
use App\Filament\Tenant\Resources\ServiceResource;
use App\Filament\Tenant\Resources\StaffResource;
use App\Filament\Tenant\Resources\SubscriberResource;
use App\Models\Booking;
use App\Models\EmailCampaign;
use App\Models\EmailTemplate;
use App\Models\Package;
use App\Models\Service;
use App\Models\SubscriptionPlan;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Services\BookingAddonRequest;
use App\Services\Mail\CampaignSender;
use App\Services\ManualPaymentLinks;
use App\Services\ReviewRequests;
use App\Support\PlanFeatures;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed());

function moduleTenant(): Tenant
{
    return Tenant::query()->where('slug', 'demo-travel')->sole();
}

function moduleOwner(): TenantUser
{
    return TenantUser::query()->withoutGlobalScopes()->where('email', 'staff@example.com')->sole();
}

function switchModulesOff(string ...$modules): void
{
    SubscriptionPlan::query()->where('name', 'Starter')->sole()->update(['features' => array_fill_keys($modules, false)]);
}

dataset('module pages', [
    'campaigns' => [PlanFeatures::EMAIL_CAMPAIGNS, fn () => EmailCampaignResource::getUrl(panel: 'tenant')],
    'campaign template create' => [PlanFeatures::CAMPAIGN_TEMPLATES, fn () => EmailTemplateResource::getUrl('create', panel: 'tenant')],
    'campaign templates tab' => [PlanFeatures::CAMPAIGN_TEMPLATES, fn () => EmailTemplateResource::getUrl(parameters: ['tab' => 'marketing'], panel: 'tenant')],
    'subscribers' => [PlanFeatures::SUBSCRIBERS, fn () => SubscriberResource::getUrl(panel: 'tenant')],
    'reviews' => [PlanFeatures::REVIEWS, fn () => ReviewSettings::getUrl(panel: 'tenant')],
    'manual payments' => [PlanFeatures::MANUAL_PAYMENTS, fn () => PaymentMethodResource::getUrl(panel: 'tenant')],
    'audit log' => [PlanFeatures::AUDIT_LOG, fn () => ActivityLogResource::getUrl(panel: 'tenant')],
    'staff' => [PlanFeatures::STAFF, fn () => StaffResource::getUrl(panel: 'tenant')],
    'roles' => [PlanFeatures::STAFF_ROLES, fn () => RoleResource::getUrl(panel: 'tenant')],
    'waitlists' => [PlanFeatures::WAITLISTS, fn () => BookingWaitlistResource::getUrl(panel: 'tenant')],
    'services' => [PlanFeatures::SERVICES, fn () => ServiceResource::getUrl(panel: 'tenant')],
    'booking reminders' => [PlanFeatures::BOOKING_REMINDERS, fn () => ReminderSettings::getUrl(panel: 'tenant')],
]);

it('opens a module\'s page only while the plan includes it, and says why when it does not', function (string $module, string $url) {
    // The staff panel answers on the agency's subdomain, which actingAsStaff() points relative URLs at.
    $url = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    $this->actingAsStaff(moduleOwner());
    $this->get($url)->assertOk();

    switchModulesOff($module);
    app()->forgetScopedInstances();
    $this->actingAsStaff(moduleOwner());

    $this->get($url)->assertForbidden()->assertSee(PlanFeatures::message($module));
})->with('module pages');

it('refuses a module\'s actions even though the role allows them', function () {
    $owner = moduleOwner();
    app(TenantContext::class)->set($owner->tenant);
    expect(Gate::forUser($owner)->allows('create', Service::class))->toBeTrue();

    switchModulesOff(PlanFeatures::SERVICES);

    expect(Gate::forUser($owner->fresh())->allows('create', Service::class))->toBeFalse();
});

it('keeps transactional emails editable without campaign templates', function () {
    switchModulesOff(PlanFeatures::CAMPAIGN_TEMPLATES);
    $owner = moduleOwner();
    app(TenantContext::class)->set($owner->tenant);
    $transactional = EmailTemplate::query()->where('category', EmailTemplate::CATEGORY_TRANSACTIONAL)->firstOrFail();

    expect(Gate::forUser($owner)->allows('update', $transactional))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('create', EmailTemplate::class))->toBeFalse();
});

it('switches a dependent module off with its parent', function (string $parent, string $child) {
    SubscriptionPlan::query()->where('name', 'Starter')->sole()->update(['features' => [$parent => false, $child => true]]);

    expect(SubscriptionPlan::query()->where('name', 'Starter')->sole()->features[$child])->toBeFalse()
        ->and(PlanFeatures::allows(moduleTenant(), $child))->toBeFalse();
})->with([
    [PlanFeatures::EMAIL_CAMPAIGNS, PlanFeatures::CAMPAIGN_TEMPLATES],
    [PlanFeatures::STAFF, PlanFeatures::STAFF_ROLES],
]);

it('switches the dependent toggle off in the plan form', function () {
    Filament::setCurrentPanel('admin');
    $plan = SubscriptionPlan::query()->where('name', 'Starter')->sole();

    Livewire::actingAs(SuperAdmin::query()->sole(), 'super_admin')->test(EditSubscriptionPlan::class, ['record' => $plan->getRouteKey()])
        ->set('data.features.staff', false)
        ->assertSet('data.features.staff_roles', false)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($plan->refresh()->features[PlanFeatures::STAFF_ROLES])->toBeFalse();
});

it('rejects API requests for a module the plan switches off', function (string $module, string $path) {
    switchModulesOff($module);

    $this->postJson($path, [])->assertForbidden()->assertJsonPath('message', PlanFeatures::message($module));
})->with([
    'subscribe' => [PlanFeatures::SUBSCRIBERS, '/api/v1/subscribers?tenant=demo-travel'],
    'waitlist' => [PlanFeatures::WAITLISTS, '/api/v1/departures/1/waitlist?tenant=demo-travel'],
]);

it('stops offering bank details without Manual Payments', function () {
    switchModulesOff(PlanFeatures::MANUAL_PAYMENTS);
    $tenant = moduleTenant();

    $this->get(app(ManualPaymentLinks::class)->url($tenant))->assertNotFound();
    expect(app(ManualPaymentLinks::class)->isAvailable($tenant->id))->toBeFalse();
});

it('does not attach a service to a booking without Services', function () {
    switchModulesOff(PlanFeatures::SERVICES);
    app(TenantContext::class)->set(moduleTenant());
    $booking = Booking::query()->create(['customer_id' => moduleTenant()->customers()->withoutGlobalScopes()->value('id'), 'trip_name' => 'Trek']);
    $service = Service::query()->firstOrFail();

    expect(fn () => app(BookingAddonRequest::class)->request($booking, $service, 1, 'a@b.test'))
        ->toThrow(LogicException::class, PlanFeatures::message(PlanFeatures::SERVICES));
});

it('keeps a package\'s add-on services when saved without Services', function () {
    switchModulesOff(PlanFeatures::SERVICES);
    $this->actingAsStaff(moduleOwner());
    app(TenantContext::class)->set(moduleTenant());
    $package = Package::query()->where('slug', 'everest-base-camp-trek')->sole();

    PackageFormState::sync($package, [], []);

    expect($package->serviceLinks()->count())->toBe(1);
});

it('closes public review links without Reviews', function () {
    app(TenantContext::class)->set(moduleTenant());
    $booking = Booking::query()->create(['customer_id' => moduleTenant()->customers()->withoutGlobalScopes()->value('id'), 'trip_name' => 'Trek']);
    $url = app(ReviewRequests::class)->url($booking);
    app(TenantContext::class)->clear();
    $this->get($url)->assertOk();

    switchModulesOff(PlanFeatures::REVIEWS);

    $this->get($url)->assertNotFound();
});

it('does not send an already queued campaign once Campaigns is off', function () {
    app(TenantContext::class)->set(moduleTenant());
    $campaign = EmailCampaign::query()->create([
        'owner_type' => EmailCampaign::OWNER_TENANT, 'name' => 'Spring offers', 'template_id' => EmailTemplate::query()->value('id'), 'audience_type' => 'customers', 'status' => 'queued',
    ]);
    app(TenantContext::class)->clear();
    switchModulesOff(PlanFeatures::EMAIL_CAMPAIGNS);
    Mail::fake();

    app(CampaignSender::class)->sendBatch($campaign->id);

    expect($campaign->refresh()->status)->toBe('failed')
        ->and($campaign->recipients()->count())->toBe(0);
});
