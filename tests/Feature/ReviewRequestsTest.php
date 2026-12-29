<?php

use App\Filament\Portal\Pages\Reviews;
use App\Filament\Tenant\Pages\ReviewSettings;
use App\Filament\Tenant\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Tenant\Resources\CustomerResource\Pages\ListCustomers;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\TenantReviewChannel;
use App\Models\TenantUser;
use App\Notifications\ReviewRequest;
use App\Services\ReviewRequests;
use App\Support\TenantContext;
use Database\Seeders\PermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());

function reviewTenant(array $settings = ['enabled' => true, 'delay_hours' => 24], string $slug = 'northwind-travel'): Tenant
{
    $tenant = Tenant::factory()->create(['name' => str($slug)->headline()->toString(), 'slug' => $slug, 'review_settings' => $settings]);
    app(TenantContext::class)->set($tenant);

    return $tenant;
}

function reviewBooking(string $status = 'completed'): Booking
{
    return Booking::query()->create([
        'customer_id' => Customer::factory()->create()->id,
        'trip_name' => 'Manaslu Circuit',
        'status' => $status,
    ]);
}

test('a review request goes out once, only after the delay since completion', function () {
    reviewTenant();
    TenantReviewChannel::factory()->create();
    $booking = reviewBooking('confirmed');
    $booking->update(['status' => 'completed']);

    $this->travel(23)->hours();
    expect(app(ReviewRequests::class)->sendDue())->toBe(0);

    $this->travel(2)->hours();
    $this->artisan('app:send-review-requests')->assertSuccessful();
    $this->artisan('app:send-review-requests')->assertSuccessful();

    Notification::assertSentToTimes($booking->customer, ReviewRequest::class, 1);
});

test('nothing is sent automatically when switched off, without a review site, or for old trips', function () {
    reviewTenant(['enabled' => false, 'delay_hours' => 2], 'switched-off');
    TenantReviewChannel::factory()->create();
    reviewBooking();

    reviewTenant(['enabled' => true, 'delay_hours' => 2], 'no-sites');
    TenantReviewChannel::factory()->inactive()->create();
    reviewBooking();

    reviewTenant(['enabled' => true, 'delay_hours' => 2], 'old-trips');
    TenantReviewChannel::factory()->create();
    $this->travel(-20)->days();
    reviewBooking();
    $this->travelBack();

    $this->travel(3)->hours();

    expect(app(ReviewRequests::class)->sendDue())->toBe(0);
    Notification::assertNothingSentTo(Customer::withoutGlobalScopes()->get());
});

test('reopening a completed booking stops the pending request', function () {
    reviewTenant();
    TenantReviewChannel::factory()->create();
    $booking = reviewBooking();
    $booking->update(['status' => 'ongoing']);

    $this->travel(25)->hours();

    expect($booking->completed_at)->toBeNull()
        ->and(app(ReviewRequests::class)->sendDue())->toBe(0);
});

test('the review page shows only the agency\'s active sites and needs a valid signature', function () {
    reviewTenant(slug: 'other-travel');
    TenantReviewChannel::factory()->create(['url' => 'https://example.com/other-agency']);
    reviewTenant();
    TenantReviewChannel::factory()->create(['url' => 'https://example.com/our-google']);
    TenantReviewChannel::factory()->inactive()->create(['url' => 'https://example.com/hidden']);
    $url = app(ReviewRequests::class)->url(reviewBooking());
    app(TenantContext::class)->clear();

    $this->get($url)
        ->assertOk()
        ->assertSee('Review us on Google')
        ->assertSee('https://example.com/our-google')
        ->assertDontSee('https://example.com/hidden')
        ->assertDontSee('https://example.com/other-agency');

    $this->get(strtok($url, '?'))->assertForbidden();
});

test('a tenant owner saves review sites and the automatic delay, and only web links are accepted', function () {
    $tenant = reviewTenant([]);
    $owner = TenantUser::factory()->create(['tenant_id' => $tenant->id]);
    $owner->assignRole(Role::firstOrCreate(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $tenant->id]));
    Filament::setCurrentPanel('tenant');

    $page = Livewire::actingAs($owner, 'tenant')
        ->test(ReviewSettings::class)
        ->set('data.channels', ['one' => ['platform' => 'trustpilot', 'label' => null, 'url' => 'javascript:alert(1)', 'is_active' => true]])
        ->set('data.enabled', true)
        ->set('data.delay_hours', 48)
        ->call('save')
        ->assertHasErrors(['data.channels.one.url']);

    $page->set('data.channels.one.url', 'https://www.trustpilot.com/evaluate/northwind.example')
        ->call('save')
        ->assertHasNoErrors();

    expect(app(ReviewRequests::class)->settingsFor($tenant->fresh()))->toBe(['enabled' => true, 'delay_hours' => 48])
        ->and(TenantReviewChannel::query()->sole()->url)->toBe('https://www.trustpilot.com/evaluate/northwind.example');
});

test('staff can send the review request from a completed booking', function () {
    $tenant = reviewTenant(['enabled' => false]);
    (new PermissionSeeder)->run();
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create(['tenant_id' => $tenant->id]);
    $owner->assignRole(Role::firstOrCreate(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $tenant->id]));
    TenantReviewChannel::factory()->create();
    $booking = reviewBooking();
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')
        ->test(EditBooking::class, ['record' => $booking->id])
        ->callAction('sendReviewRequest');

    Notification::assertSentTo($booking->customer, ReviewRequest::class);
    expect($booking->fresh()->review_requested_at)->not->toBeNull();
});

test('staff invite customers from the customer list, once per completed trip in bulk', function () {
    $tenant = reviewTenant(['enabled' => false]);
    (new PermissionSeeder)->run();
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create(['tenant_id' => $tenant->id]);
    $owner->assignRole(Role::firstOrCreate(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $tenant->id]));
    TenantReviewChannel::factory()->create();
    $single = reviewBooking()->customer;
    $invited = reviewBooking();
    app(ReviewRequests::class)->send($invited);
    $unfinished = reviewBooking('confirmed')->customer;
    $booking = reviewBooking();
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')
        ->test(ListCustomers::class)
        ->assertActionHidden(TestAction::make('sendReviewInvitation')->table($unfinished))
        ->callAction(TestAction::make('sendReviewInvitation')->table($single))
        ->selectTableRecords([$booking->customer_id, $invited->customer_id, $unfinished->id])
        ->callAction(TestAction::make('sendReviewInvitations')->table()->bulk())
        ->filterTable('review_invitation', 'sent')
        ->assertCanSeeTableRecords([$single, $invited->customer, $booking->customer])
        ->assertCanNotSeeTableRecords([$unfinished]);

    Notification::assertSentToTimes($single, ReviewRequest::class, 1);
    Notification::assertSentToTimes($booking->customer, ReviewRequest::class, 1);
    Notification::assertSentToTimes($invited->customer, ReviewRequest::class, 1);
    Notification::assertNotSentTo($unfinished, ReviewRequest::class);

    $url = app(ReviewRequests::class)->url($booking->fresh());
    app(TenantContext::class)->clear();
    $this->get($url)->assertOk();

    expect($booking->fresh()->reviewInvitationStatus())->toBe('opened');
});

test('the portal lists only the signed-in customer\'s completed trips', function () {
    reviewTenant();
    TenantReviewChannel::factory()->create();
    $mine = reviewBooking();
    $someoneElses = reviewBooking();
    Filament::setCurrentPanel('portal');

    Livewire::actingAs($mine->customer, 'customer')
        ->test(Reviews::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$someoneElses]);
});
