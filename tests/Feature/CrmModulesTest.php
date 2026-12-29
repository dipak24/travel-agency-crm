<?php

use App\Enums\BookingType;
use App\Filament\Tenant\Resources\BookingResource\Pages\CreateBooking;
use App\Filament\Tenant\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Tenant\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Tenant\Resources\CustomerResource\Pages\ListCustomers;
use App\Filament\Tenant\Resources\LeadResource\Pages\ListLeads;
use App\Filament\Tenant\Resources\RoleResource;
use App\Models\Booking;
use App\Models\BookingTraveler;
use App\Models\Country;
use App\Models\Customer;
use App\Models\FixedDeparture;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Package;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Policies\BookingPolicy;
use App\Policies\BookingTravelerPolicy;
use App\Policies\CustomerPolicy;
use App\Policies\LeadPolicy;
use App\Policies\RolePolicy;
use App\Policies\TenantUserPolicy;
use App\Services\LeadConversion;
use App\Support\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use LogicException;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function crmTenant(string $name, string $slug): Tenant
{
    return Tenant::factory()->create(['name' => $name, 'slug' => $slug]);
}

test('customers and leads are isolated between tenants', function () {
    $firstTenant = crmTenant('First Agency', 'first-agency');
    $secondTenant = crmTenant('Second Agency', 'second-agency');

    app(TenantContext::class)->set($firstTenant);
    $customer = Customer::factory()->create(['email' => 'customer@example.com']);
    $lead = Lead::query()->create([
        'customer_id' => $customer->id,
        'origin' => 'referral',
        'destination' => 'Pokhara',
    ]);

    app(TenantContext::class)->set($secondTenant);

    expect(Customer::query()->find($customer->id))->toBeNull()
        ->and(Lead::query()->find($lead->id))->toBeNull();
    expect(Customer::query()->withoutGlobalScopes()->find($customer->id)->tenant_id)
        ->toBe($firstTenant->id);
});

test('booking policy restricts booking access to authorized tenant staff', function () {
    $tenant = crmTenant('First Agency', 'first-agency');
    $otherTenant = crmTenant('Second Agency', 'second-agency');
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create();
    $owner->assignRole(Role::create([
        'name' => 'Tenant Owner',
        'guard_name' => 'tenant',
        'team_id' => $tenant->id,
    ]));
    $booking = Booking::query()->create([
        'customer_id' => Customer::factory()->create()->id,
        'trip_name' => 'Local trip',
    ]);
    app(TenantContext::class)->set($otherTenant);
    $otherStaff = TenantUser::factory()->create();
    app(TenantContext::class)->set($tenant);
    $owner = $owner->fresh();

    expect((new BookingPolicy)->view($owner, $booking))->toBeTrue()
        ->and((new BookingPolicy)->view($otherStaff, $booking))->toBeFalse();
});

test('a tenant staff member can create a booking for a brand-new guest customer inline', function () {
    $tenant = crmTenant('First Agency', 'first-agency');
    $this->seed();

    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create();
    $ownerRole = Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $tenant->id)->firstOrFail();
    $owner->assignRole($ownerRole);

    Filament::setCurrentPanel('tenant');

    $test = Livewire::actingAs($owner, 'tenant')->test(CreateBooking::class)
        ->mountAction(TestAction::make('createOption')->schemaComponent('customer_id'))
        ->set('mountedActions.0.data.full_name', 'Walk-in Guest')
        ->set('mountedActions.0.data.nationality_id', Country::query()->where('phone_code', '+1')->value('id') ?? Country::factory()->create(['phone_code' => '+1'])->id)
        ->set('mountedActions.0.data.email', 'guest@example.test')
        ->set('mountedActions.0.data.mobile_number', '555-0100')
        ->set('mountedActions.0.data.type', 'individual')
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $guest = Customer::query()->where('email', 'guest@example.test')->firstOrFail();

    expect($guest->tenant_id)->toBe($tenant->id)
        ->and((int) $test->get('data.customer_id'))->toBe($guest->id);

    $test->set('data.trip_name', 'Guest Getaway')
        ->set('data.start_date', now()->addMonth()->toDateString())
        ->set('data.duration_days', 5)
        ->set('data.status', 'pending')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Booking::query()->where('customer_id', $guest->id)->where('trip_name', 'Guest Getaway')->exists())->toBeTrue();
});

test('a sales agent, not just the tenant owner, can create a booking directly', function () {
    $tenant = crmTenant('First Agency', 'first-agency');
    $this->seed();

    app(TenantContext::class)->set($tenant);
    $sales = TenantUser::factory()->create();
    $salesRole = Role::query()->where('name', 'Sales Agent')->where('guard_name', 'tenant')->where('team_id', $tenant->id)->firstOrFail();
    $sales->assignRole($salesRole);
    $customer = Customer::factory()->create();

    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($sales, 'tenant')->test(CreateBooking::class)
        ->assertOk()
        ->set('data.customer_id', $customer->id)
        ->set('data.trip_name', 'Direct Sale Trip')
        ->set('data.start_date', now()->addMonth()->toDateString())
        ->set('data.duration_days', 5)
        ->set('data.status', 'pending')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Booking::query()->where('customer_id', $customer->id)->where('trip_name', 'Direct Sale Trip')->exists())->toBeTrue();
});

test('booking travelers are encrypted and isolated by tenant', function () {
    $tenant = crmTenant('First Agency', 'first-agency');
    $otherTenant = crmTenant('Second Agency', 'second-agency');

    app(TenantContext::class)->set($tenant);
    $staff = TenantUser::factory()->create();
    $role = Role::create([
        'name' => 'Operations',
        'guard_name' => 'tenant',
        'team_id' => $tenant->id,
    ]);
    $staff->assignRole($role);
    $booking = Booking::query()->create([
        'customer_id' => Customer::factory()->create()->id,
        'trip_name' => 'Local trip',
    ]);
    $traveler = BookingTraveler::query()->create([
        'booking_id' => $booking->id,
        'name' => 'Asha Traveler',
        'passport_no' => 'P1234567',
        'document_status' => 'pending',
    ]);

    expect($traveler->passport_no)->toBe('P1234567')
        ->and(BookingTraveler::query()->withoutGlobalScopes()->find($traveler->id)->tenant_id)
        ->toBe($tenant->id)
        ->and((new BookingTravelerPolicy)->view($staff, $traveler))->toBeTrue();

    app(TenantContext::class)->set($otherTenant);

    expect(BookingTraveler::query()->find($traveler->id))->toBeNull();
});

test('travellers are managed on the booking form, keeping passport numbers and within the pax count', function () {
    $tenant = crmTenant('First Agency', 'first-agency');
    $this->seed();

    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create();
    $ownerRole = Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $tenant->id)->firstOrFail();
    $owner->assignRole($ownerRole);
    $booking = Booking::query()->create([
        'customer_id' => Customer::factory()->create()->id,
        'trip_name' => 'Local trip',
        'pax_count' => 2,
        'duration_days' => 3,
        'start_date' => now()->addMonth()->toDateString(),
    ]);
    $traveler = $booking->travelers()->create(['name' => 'Nested Traveler', 'passport_no' => 'P1234567']);

    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test(EditBooking::class, ['record' => $booking->getRouteKey()])
        ->assertSet("data.travelers.record-{$traveler->id}.passport_no", 'P1234567')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($traveler->fresh()->passport_no)->toBe('P1234567');

    $booking->travelers()->create(['name' => 'Second Traveler']);

    Livewire::actingAs($owner, 'tenant')->test(EditBooking::class, ['record' => $booking->getRouteKey()])
        ->set('data.pax_count', 1)
        ->call('save')
        ->assertHasFormErrors(['travelers']);
});

test('a lead converts to a booking and reserves fixed departure capacity', function () {
    $tenant = crmTenant('Travel Agency', 'travel-agency');
    app(TenantContext::class)->set($tenant);
    $staff = TenantUser::factory()->create();
    $customer = Customer::factory()->create();
    $package = Package::query()->create([
        'name' => 'Mountain Escape',
        'slug' => 'mountain-escape',
        'package_code' => 'ME-01',
        'duration_days' => 4,
        'sales_price' => 125000,
        'status' => 'published',
        'itinerary' => '<p><strong>Arrival</strong></p><p>Welcome</p>',
    ]);
    $departure = FixedDeparture::query()->create([
        'package_id' => $package->id,
        'start_date' => now()->addMonth(),
        'end_date' => now()->addMonth()->addDays(3),
        'total_slots' => 5,
    ]);
    $lead = Lead::query()->create([
        'customer_id' => $customer->id,
        'origin' => 'manual',
        'destination' => 'Mountain Escape',
        'pax_count' => 2,
        'status' => 'negotiating',
    ]);

    $booking = app(LeadConversion::class)->convert($lead, $package->id, $departure, $staff);

    expect($booking->lead_id)->toBe($lead->id)
        ->and($booking->customer_id)->toBe($customer->id)
        ->and($booking->booked_itinerary)->toContain('Arrival')->toContain('Welcome')
        ->and($booking->booking_type)->toBe(BookingType::FixedGroup)
        ->and($booking->per_person_price)->toBe(125000)
        ->and($booking->total_amount)->toBe(250000);
    expect($departure->fresh()->booked_slots)->toBe(2);
    expect($lead->fresh()->status)->toBe('won');
});

test('lead conversion never uses another tenant\'s customer and happens only once', function () {
    $firstTenant = crmTenant('First Agency', 'first-agency');
    $secondTenant = crmTenant('Second Agency', 'second-agency');
    app(TenantContext::class)->set($firstTenant);
    app(TenantContext::class)->set($secondTenant);
    $otherTenantsCustomer = Customer::factory()->create(['email' => 'shared@example.com']);
    app(TenantContext::class)->set($firstTenant);

    $lead = Lead::query()->create(['origin' => 'manual', 'full_name' => 'Sam Rai', 'email' => 'shared@example.com']);
    $booking = app(LeadConversion::class)->convert($lead);

    expect($booking->customer_id)->not->toBe($otherTenantsCustomer->id)
        ->and($booking->customer->tenant_id)->toBe($firstTenant->id);

    expect(fn () => app(LeadConversion::class)->convert($lead))
        ->toThrow(LogicException::class);
});

test('staff roles are scoped to a tenant and can be assigned to staff', function () {
    $firstTenant = crmTenant('First Agency', 'first-agency');
    $secondTenant = crmTenant('Second Agency', 'second-agency');

    app(TenantContext::class)->set($firstTenant);
    $staff = TenantUser::factory()->create();
    $role = Role::create([
        'name' => 'Sales Agent',
        'guard_name' => 'tenant',
        'team_id' => $firstTenant->id,
    ]);
    $staff->assignRole($role);

    app(TenantContext::class)->set($secondTenant);
    $otherRole = Role::create([
        'name' => 'Operations',
        'guard_name' => 'tenant',
        'team_id' => $secondTenant->id,
    ]);

    expect(RoleResource::getEloquentQuery()->whereKey($role->id)->exists())->toBeFalse()
        ->and(RoleResource::getEloquentQuery()->whereKey($otherRole->id)->exists())->toBeTrue();

    app(TenantContext::class)->set($firstTenant);
    expect($staff->fresh()->hasRole('Sales Agent'))->toBeTrue();
});

test('CRM policies enforce tenant ownership and staff responsibilities', function () {
    $tenant = crmTenant('First Agency', 'first-agency');
    $otherTenant = crmTenant('Second Agency', 'second-agency');
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create();
    $ownerRole = Role::create(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $tenant->id]);
    $owner->assignRole($ownerRole);
    $sales = TenantUser::factory()->create();
    $salesRole = Role::create(['name' => 'Sales Agent', 'guard_name' => 'tenant', 'team_id' => $tenant->id]);
    $sales->assignRole($salesRole);
    $customer = Customer::factory()->create();
    $lead = Lead::query()->create(['origin' => 'manual']);
    app(TenantContext::class)->set($otherTenant);
    $otherCustomer = Customer::withoutGlobalScopes()->create([
        'tenant_id' => $otherTenant->id,
        'full_name' => 'Other Customer',
        'email' => 'other@example.com',
    ]);
    app(TenantContext::class)->set($tenant);

    expect((new CustomerPolicy)->update($sales, $customer)->allowed())->toBeTrue()
        ->and((new CustomerPolicy)->update($sales, $otherCustomer)->denied())->toBeTrue()
        ->and((new LeadPolicy)->update($sales, $lead)->allowed())->toBeTrue()
        ->and((new TenantUserPolicy)->create($owner))->toBeTrue()
        ->and((new RolePolicy)->create($owner))->toBeTrue();
});

test('a tenant owner can delete a lead from the list', function () {
    $tenant = crmTenant('First Agency', 'first-agency');
    $this->seed();
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create();
    $ownerRole = Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $tenant->id)->firstOrFail();
    $owner->assignRole($ownerRole);

    $lead = Lead::query()->create(['origin' => 'manual']);

    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test(ListLeads::class)
        ->callAction(TestAction::make('delete')->table($lead));

    expect(Lead::query()->whereKey($lead->id)->exists())->toBeFalse();
});

test('a customer with no bookings or invoices can be deleted, but one with either cannot', function () {
    $tenant = crmTenant('First Agency', 'first-agency');
    $this->seed();
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create();
    $ownerRole = Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $tenant->id)->firstOrFail();
    $owner->assignRole($ownerRole);

    $deletable = Customer::factory()->create();
    $withBooking = Customer::factory()->create();
    Booking::query()->create(['customer_id' => $withBooking->id, 'trip_name' => 'Has a booking']);
    $withInvoiceOnly = Customer::factory()->create();
    Invoice::query()->create([
        'customer_id' => $withInvoiceOnly->id, 'amount' => 5000, 'total' => 5000,
        'currency' => 'USD', 'status' => 'issued', 'purpose' => 'gift_voucher_purchase',
    ]);

    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test(ListCustomers::class)
        ->callAction(TestAction::make('delete')->table($deletable));

    expect(Customer::query()->whereKey($deletable->id)->exists())->toBeFalse();

    Livewire::actingAs($owner, 'tenant')->test(ListCustomers::class)
        ->callAction(TestAction::make('delete')->table($withInvoiceOnly));

    expect(Customer::query()->whereKey($withInvoiceOnly->id)->exists())->toBeTrue();

    Livewire::actingAs($owner, 'tenant')->test(ListCustomers::class)
        ->callAction(TestAction::make('delete')->table($withBooking));

    expect(Customer::query()->whereKey($withBooking->id)->exists())->toBeTrue();
});

test('cancelling a booking releases its fixed-departure slot and is hidden once already cancelled or completed', function () {
    $tenant = crmTenant('First Agency', 'first-agency');
    $this->seed();
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create();
    $ownerRole = Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $tenant->id)->firstOrFail();
    $owner->assignRole($ownerRole);

    $customer = Customer::factory()->create();
    $package = Package::query()->create(['name' => 'K2 Base Camp', 'slug' => 'k2', 'package_code' => 'K2-1', 'duration_days' => 20]);
    $departure = FixedDeparture::query()->create([
        'package_id' => $package->id, 'start_date' => now()->addMonth(), 'end_date' => now()->addMonth()->addDays(20),
        'total_slots' => 10, 'booked_slots' => 4, 'status' => 'open',
    ]);
    $booking = Booking::query()->create([
        'customer_id' => $customer->id, 'trip_name' => 'K2 trip', 'fixed_departure_id' => $departure->id,
        'pax_count' => 2, 'status' => 'confirmed',
    ]);

    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test(ListBookings::class)
        ->callAction(TestAction::make('cancelBooking')->table($booking));

    expect($booking->refresh()->status)->toBe('cancelled')
        ->and($departure->refresh()->booked_slots)->toBe(2);

    Livewire::actingAs($owner, 'tenant')->test(ListBookings::class)
        ->assertActionHidden(TestAction::make('cancelBooking')->table($booking));
});
