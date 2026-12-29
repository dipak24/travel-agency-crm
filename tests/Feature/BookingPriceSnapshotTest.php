<?php

use App\Enums\BookingType;
use App\Filament\Tenant\Resources\BookingResource\Pages\CreateBooking;
use App\Filament\Tenant\Resources\BookingResource\Pages\EditBooking;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\GroupDiscountTier;
use App\Models\Invoice;
use App\Models\Package;
use App\Models\PromoCode;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Services\BookingInvoicing;
use App\Services\BookingPricing;
use App\Services\InvoicePromoRedemption;
use App\Support\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->tenant = Tenant::factory()->create(['name' => 'Himalayan Trails', 'slug' => 'himalayan-trails']);
    $this->seed();
    app(TenantContext::class)->set($this->tenant);
    $owner = TenantUser::factory()->create(['tenant_id' => $this->tenant->id]);
    $owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $this->tenant->id)->firstOrFail());
    $this->actingAs($owner, 'tenant');
    Filament::setCurrentPanel('tenant');

    $this->package = Package::factory()->create(['sales_price' => 100000]);
    $this->tier = GroupDiscountTier::query()->create(['package_id' => $this->package->id, 'min_pax' => 4, 'discount_type' => 'percentage', 'discount_value' => 10]);
    $this->booking = Booking::factory()->create([
        'customer_id' => Customer::factory()->create()->id,
        'package_id' => $this->package->id,
        'booking_type' => BookingType::PrivateGroup,
        'pax_count' => 5,
        'duration_days' => 3,
        'start_date' => now()->addMonth()->toDateString(),
        'per_person_price' => 100000,
    ]);
    $this->pricing = app(BookingPricing::class);
    $this->invoicing = app(BookingInvoicing::class);
    $this->pricing->recalculate($this->booking);
});

it('keeps the group discount a booking was made at when the tier changes', function () {
    $this->tier->update(['discount_value' => 50]);
    $this->pricing->recalculate($this->booking->fresh());

    expect($this->booking->fresh()->group_discount_amount)->toBe(50000)
        ->and($this->booking->fresh()->total_amount)->toBe(450000);

    $this->tier->delete();
    $this->pricing->recalculate($this->booking->fresh());

    expect($this->booking->fresh()->total_amount)->toBe(450000)
        ->and($this->booking->fresh()->group_discount_tier_id)->toBeNull();
});

it('rebuilds the draft invoice when the booking price changes', function () {
    $draft = $this->invoicing->createDraft($this->booking);
    $draft->items()->create(['description' => 'Visa handling', 'qty' => 1, 'unit_price' => 2000, 'total' => 2000]);

    $this->booking->update(['pax_count' => 6]);
    $this->pricing->recalculate($this->booking);

    expect($draft->fresh()->total)->toBe(542000)
        ->and($draft->items()->where('description', 'Visa handling')->exists())->toBeTrue()
        ->and(Invoice::query()->count())->toBe(1);
});

it('leaves an issued invoice alone and bills only the difference', function () {
    $issued = $this->invoicing->createDraft($this->booking, status: 'sent');
    $breakdown = $issued->fresh()->booking_breakdown;

    $this->booking->update(['pax_count' => 6]);
    $this->pricing->recalculate($this->booking);

    expect($issued->fresh()->total)->toBe(450000)
        ->and($issued->fresh()->bookingBreakdown())->toBe($breakdown)
        ->and($this->invoicing->uninvoiced($this->booking->fresh()))->toBe(90000)
        ->and($this->invoicing->createDraft($this->booking)->total)->toBe(90000);
});

it('recalculates from unsaved edits without saving or discarding them', function () {
    $this->tier->update(['discount_value' => 50]);

    Livewire::test(EditBooking::class, ['record' => $this->booking->getRouteKey()])
        ->set('data.pax_count', 6)
        ->set('data.trip_name', 'Not saved yet')
        ->callAction(TestAction::make('recalculatePrice')->schemaComponent('price-summary'))
        ->assertNotified('Price recalculated: USD 5,400.00')
        ->assertSet('data.trip_name', 'Not saved yet');

    expect($this->booking->fresh()->pax_count)->toBe(5);
});

it('takes today\'s price and discount only when staff ask for them', function () {
    $this->package->update(['sales_price' => 120000]);
    $this->tier->update(['discount_value' => 20]);

    Livewire::test(EditBooking::class, ['record' => $this->booking->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->booking->fresh()->total_amount)->toBe(450000);

    Livewire::test(EditBooking::class, ['record' => $this->booking->getRouteKey()])
        ->callAction(TestAction::make('useCurrentPackagePrice')->schemaComponent('price-summary'))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->booking->fresh()->total_amount)->toBe(480000);
});

it('prices a new package booking on the server, ignoring a typed price', function () {
    Livewire::test(CreateBooking::class)
        ->set('data.customer_id', $this->booking->customer_id)
        ->set('data.package_id', $this->package->id)
        ->set('data.start_date', now()->addMonth()->toDateString())
        ->set('data.per_person_price', 1)
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Booking::query()->latest('id')->first()->total_amount)->toBe(100000);
});

it('rejects a promo code that does not exist and a discount without a reason', function (string $field, mixed $value, string $errorField) {
    Livewire::test(EditBooking::class, ['record' => $this->booking->getRouteKey()])
        ->set("data.{$field}", $value)
        ->call('save')
        ->assertHasFormErrors([$errorField]);
})->with([
    'unknown promo code' => ['promo_code', 'NOPE', 'promo_code'],
    'discount without a reason' => ['staff_discount_amount', 10, 'staff_discount_reason'],
]);

it('records an invoice promo code on the booking once, so both totals match', function () {
    PromoCode::query()->create(['code' => 'SAVE10', 'discount_type' => 'percent', 'discount_value' => 10]);
    $draft = $this->invoicing->createDraft($this->booking);

    app(InvoicePromoRedemption::class)->apply($draft, 'save10');

    expect($this->booking->fresh()->total_amount)->toBe(405000)
        ->and($draft->fresh()->total)->toBe(405000)
        ->and(fn () => app(InvoicePromoRedemption::class)->apply($draft->fresh(), 'SAVE10'))->toThrow(LogicException::class);
});

it('points out a per-person add-on that does not cover every traveller', function () {
    $service = Service::factory()->create(['name' => 'Airport transfer', 'pricing_unit' => 'per_person']);
    $this->booking->addons()->create(['service_id' => $service->id, 'name' => 'Airport transfer', 'unit_price' => 1000, 'price' => 2000, 'quantity' => 2, 'status' => 'approved', 'added_by' => 'staff']);

    Livewire::test(EditBooking::class, ['record' => $this->booking->getRouteKey()])
        ->assertSee('Priced per person but not for all 5 travellers: Airport transfer × 2.');
});
