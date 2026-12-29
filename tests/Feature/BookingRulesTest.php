<?php

use App\Enums\BookingType;
use App\Filament\FieldInfo;
use App\Filament\Tenant\Resources\BookingResource;
use App\Filament\Tenant\Resources\BookingResource\Pages\CreateBooking;
use App\Filament\Tenant\Resources\BookingResource\Pages\EditBooking;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\FixedDeparture;
use App\Models\Lead;
use App\Models\Package;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Services\BookingSchedule;
use App\Services\LeadConversion;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->tenant = Tenant::factory()->create(['name' => 'Himalayan Trails', 'slug' => 'himalayan-trails']);
    $this->seed();
    app(TenantContext::class)->set($this->tenant);
    $this->owner = TenantUser::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $this->tenant->id)->firstOrFail());
    $this->customer = Customer::factory()->create();
    $this->package = Package::factory()->create(['name' => 'Everest Base Camp']);

    Filament::setCurrentPanel('tenant');
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function bookingInput(Package $package, array $overrides = []): array
{
    return [
        'booking_type' => BookingType::Individual,
        'package_id' => $package->id,
        'pax_count' => 1,
        'duration_days' => 5,
        'start_date' => now()->addMonth()->toDateString(),
        ...$overrides,
    ];
}

it('rejects an invalid new booking', function (Closure $overrides, string $field) {
    expect(fn () => app(BookingSchedule::class)->normalize(bookingInput($this->package, $overrides())))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey($field));
})->with([
    'no travellers' => [fn () => ['pax_count' => 0], 'pax_count'],
    'negative travellers' => [fn () => ['pax_count' => -2], 'pax_count'],
    'half a traveller' => [fn () => ['pax_count' => '1.5'], 'pax_count'],
    'more than 50 travellers' => [fn () => ['pax_count' => 51], 'pax_count'],
    'a start date of today' => [fn () => ['start_date' => now()->toDateString()], 'start_date'],
    'arrival on the start date' => [fn () => ['arrival_date' => now()->addMonth()->toDateString()], 'arrival_date'],
    'arrival in the past' => [fn () => ['arrival_date' => now()->subDay()->toDateString()], 'arrival_date'],
]);

it('accepts 50 travellers, a one-day trip and an arrival before the start', function () {
    $start = now()->addMonth()->toDateString();

    $data = app(BookingSchedule::class)->normalize(bookingInput($this->package, [
        'pax_count' => 50, 'duration_days' => 1, 'start_date' => $start, 'arrival_date' => now()->addWeek()->toDateString(),
    ]));

    expect($data['end_date'])->toBe($start);
});

it('judges today in the agency timezone', function () {
    $this->travelTo('2027-03-10 20:00:00');
    $this->tenant->update(['timezone' => 'Asia/Kathmandu']);

    expect(BookingSchedule::today())->toBe('2027-03-11');
});

it('offers only published packages and their departures for a new booking', function () {
    $draft = Package::factory()->create(['status' => 'draft']);
    $archived = Package::factory()->create(['status' => 'archived']);
    $open = FixedDeparture::factory()->create(['package_id' => $this->package->id]);
    FixedDeparture::factory()->create(['package_id' => $draft->id]);

    $packageIds = collect(BookingResource::packageOptions())->flatMap(fn (array $group): array => array_keys($group))->all();
    $departureIds = collect(BookingResource::departureOptions())->flatMap(fn (array $group): array => array_keys($group))->all();

    expect($packageIds)->toBe([$this->package->id])
        ->not->toContain($draft->id, $archived->id)
        ->and($departureIds)->toBe([$open->id]);
});

it('rejects a draft package submitted to the create page', function () {
    $draft = Package::factory()->create(['status' => 'draft']);

    Livewire::actingAs($this->owner, 'tenant')->test(CreateBooking::class)
        ->set('data.customer_id', $this->customer->id)
        ->set('data.package_id', $draft->id)
        ->set('data.trip_name', 'Draft trip')
        ->set('data.duration_days', 3)
        ->set('data.start_date', now()->addMonth()->toDateString())
        ->call('create')
        ->assertHasErrors(['data.package_id']);

    expect(Booking::query()->count())->toBe(0);
});

it('keeps a past booking with a since-unpublished package editable', function () {
    $booking = Booking::factory()->create([
        'customer_id' => $this->customer->id, 'package_id' => $this->package->id,
        'start_date' => now()->subMonth(), 'end_date' => now()->subMonth()->addDays(4),
    ]);
    $this->package->update(['status' => 'archived']);

    Livewire::actingAs($this->owner, 'tenant')->test(EditBooking::class, ['record' => $booking->getRouteKey()])
        ->set('data.status', 'completed')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($booking->refresh()->status)->toBe('completed');
});

it('does not convert a lead into a booking of an unpublished package', function () {
    $draft = Package::factory()->create(['status' => 'draft']);
    $lead = Lead::query()->create(['customer_id' => $this->customer->id, 'status' => 'new', 'pax_count' => 2]);

    expect(fn () => app(LeadConversion::class)->convert($lead, $draft->id))
        ->toThrow(ValidationException::class, 'Only published packages can be booked.')
        ->and(Booking::query()->count())->toBe(0)
        ->and($lead->refresh()->status)->toBe('new');
});

it('shows the travellers below the itinerary on the booking form', function () {
    Livewire::actingAs($this->owner, 'tenant')->test(CreateBooking::class)
        ->set('data.pax_count', 2)
        ->assertSeeInOrder(['Itinerary', 'Add traveller']);
});

it('shows the Booking ID only once the booking exists', function () {
    Livewire::actingAs($this->owner, 'tenant')->test(CreateBooking::class)
        ->assertDontSee('Booking ID');

    $booking = Booking::factory()->create(['customer_id' => $this->customer->id]);

    Livewire::actingAs($this->owner, 'tenant')->test(EditBooking::class, ['record' => $booking->getRouteKey()])
        ->assertSee(['Booking ID', $booking->booking_number]);
});

it('leaves the lone traveller to the customer, and follows a change of customer', function () {
    $booking = Booking::factory()->create(['customer_id' => $this->customer->id, 'pax_count' => 1, 'start_date' => now()->addMonth(), 'end_date' => now()->addMonth()->addDays(4)]);
    $booking->ensureLeadTraveller();
    $other = Customer::factory()->create();

    Livewire::actingAs($this->owner, 'tenant')->test(EditBooking::class, ['record' => $booking->getRouteKey()])
        ->assertDontSee('Add traveller')
        ->set('data.customer_id', $other->id)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($booking->travelers()->sole()->name)->toBe($other->full_name);
});

it('puts only help longer than ten words behind a tooltip', function (string $help, bool $isLong) {
    expect(FieldInfo::isLong($help))->toBe($isLong);
})->with([
    'ten words' => ['The departure sets the package, price, days and dates.', false],
    'eleven words' => ['Only published packages are shown on your website and booking pages.', true],
    'punctuation is not a word' => ['One two three four five — six seven eight nine ten', false],
]);
