<?php

use App\Filament\Portal\Resources\BookingResource\Pages\ViewBooking;
use App\Filament\Tenant\Resources\BookingResource;
use App\Filament\Tenant\Resources\BookingResource\Pages\EditBooking;
use App\Models\Booking;
use App\Models\BookingMessage;
use App\Models\Customer;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Notifications\BookingMessageReceived;
use App\Services\BookingAddonRequest;
use App\Services\BookingConversation;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->tenant = Tenant::factory()->create(['name' => 'Himalayan Trails', 'slug' => 'himalayan-trails']);
    $this->seed();
    app(TenantContext::class)->set($this->tenant);
    $this->owner = TenantUser::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $this->tenant->id)->firstOrFail());
    $this->customer = Customer::factory()->create();
    $this->booking = Booking::factory()->create(['customer_id' => $this->customer->id, 'per_person_price' => 100000, 'pax_count' => 1]);
    $this->conversation = app(BookingConversation::class);
});

it('alerts the agency once for a run of unread messages, and the customer once for a reply', function () {
    $this->conversation->fromCustomer($this->booking, $this->customer, 'Can we change hotel?', 'change');
    $this->conversation->fromCustomer($this->booking, $this->customer, 'Any 4 star one.');

    Notification::assertSentOnDemandTimes(BookingMessageReceived::class, 1);
    Notification::assertSentOnDemand(BookingMessageReceived::class, fn (BookingMessageReceived $alert, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === $this->tenant->contact_email
        && str_contains((string) $alert->toMail($to)->render(), 'Hello Himalayan Trails'));
    expect(BookingResource::getNavigationBadge())->toBe('1');

    $this->conversation->fromStaff($this->booking, $this->owner, 'Yes, we can.');
    $this->conversation->fromStaff($this->booking, $this->owner, 'Sending options.');

    Notification::assertSentToTimes($this->customer, BookingMessageReceived::class, 1);
    expect(BookingResource::getNavigationBadge())->toBeNull();
});

it('keeps a sent message exactly as it was', function () {
    $message = $this->conversation->fromCustomer($this->booking, $this->customer, 'Hello');

    expect(fn () => $message->update(['body' => 'Changed']))->toThrow(LogicException::class)
        ->and(fn () => $message->fresh()->delete())->toThrow(LogicException::class)
        ->and(BookingMessage::query()->sole()->body)->toBe('Hello');
});

it('approves an add-on request from the conversation and adds it to the price', function () {
    $service = Service::factory()->create(['price' => 5000]);
    $addon = app(BookingAddonRequest::class)->request($this->booking, $service, 2, $this->customer->email);
    $request = BookingMessage::query()->sole();
    Filament::setCurrentPanel('tenant');

    expect($request->only(['type', 'status']))->toBe(['type' => 'addon', 'status' => 'pending']);

    Livewire::actingAs($this->owner, 'tenant')->test(EditBooking::class, ['record' => $this->booking->getRouteKey()])
        ->callAction('requestStatus', data: ['status' => 'approved'], arguments: ['message' => $request->id])
        ->assertHasNoActionErrors();

    expect($request->fresh()->status)->toBe('approved')
        ->and($addon->fresh()->status)->toBe('approved')
        ->and($this->booking->fresh()->total_amount)->toBe(110000)
        ->and(BookingMessage::query()->latest('id')->first()->body)->toBe('Your add-on request is now approved.');
});

it('lets a customer send a request from the portal and read the reply', function () {
    $this->conversation->fromStaff($this->booking, $this->owner, 'Welcome aboard.');
    Filament::setCurrentPanel('portal');

    Livewire::actingAs($this->customer, 'customer')->test(ViewBooking::class, ['record' => $this->booking->getRouteKey()])
        ->assertSee('Welcome aboard.')
        ->callAction('sendMessage', data: ['type' => 'cancellation', 'body' => 'I need to cancel.'])
        ->assertHasNoActionErrors();

    expect(BookingMessage::query()->unreadByCustomer()->count())->toBe(0)
        ->and(BookingMessage::query()->latest('id')->first()->only(['type', 'status', 'sender_type']))
        ->toBe(['type' => 'cancellation', 'status' => 'pending', 'sender_type' => 'customer']);
});

it('keeps one customer out of another customer\'s booking', function () {
    $stranger = Customer::factory()->create();

    $this->actingAs($stranger, 'customer')
        ->get(portalUrl($this->tenant, "/portal/bookings/{$this->booking->id}"))
        ->assertNotFound();
});
