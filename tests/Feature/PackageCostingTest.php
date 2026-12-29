<?php

use App\Enums\PricingUnit;
use App\Filament\Tenant\Resources\PackageResource\PackageFormState;
use App\Filament\Tenant\Resources\PackageResource\Pages\CreatePackage;
use App\Models\IncludeExclude;
use App\Models\Package;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Services\PackageCosting;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('each costing unit is costed for one traveller over the trip days', function (PricingUnit $unit, int $quantity) {
    $costing = app(PackageCosting::class)->calculate(
        [['title' => 'Item', 'selected' => true, 'placement' => 'include', 'pricing_unit' => $unit->value, 'unit_price' => '12.50']],
        days: 10,
    );

    expect($costing['lines'][0]['quantity'])->toBe($quantity)
        ->and($costing['total'])->toBe(1250 * $quantity);
})->with([
    'per trip' => [PricingUnit::PerTrip, 1],
    'per day' => [PricingUnit::PerDay, 10],
    'per person' => [PricingUnit::PerPerson, 1],
    'per person per day' => [PricingUnit::PerPersonPerDay, 10],
]);

test('the price calculation tab totals only the included items and leaves the selling price to the admin', function () {
    $tenant = Tenant::factory()->create(['name' => 'Himalayan Trails', 'slug' => 'himalayan-trails']);
    $this->seed();
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create(['tenant_id' => $tenant->id]);
    $owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $tenant->id)->firstOrFail());
    $hotel = IncludeExclude::factory()->create(['title' => 'Hotel', 'type' => 'include', 'unit_price' => 4500, 'pricing_unit' => PricingUnit::PerPersonPerDay]);
    $transport = IncludeExclude::factory()->create(['title' => 'Transport', 'type' => 'include', 'unit_price' => 10000, 'pricing_unit' => PricingUnit::PerTrip]);
    $porter = IncludeExclude::factory()->exclude()->create(['title' => 'Porter', 'unit_price' => 2500, 'pricing_unit' => PricingUnit::PerDay]);
    Filament::setCurrentPanel('tenant');

    $form = Livewire::actingAs($owner, 'tenant')->test(CreatePackage::class);
    foreach ([
        'name' => 'Annapurna Circuit', 'slug' => 'annapurna-circuit', 'duration_days' => 10, 'sales_price' => '800.00',
        PackageFormState::INCLUSIONS.".item-{$hotel->id}.selected" => true,
        PackageFormState::INCLUSIONS.".item-{$transport->id}.selected" => true,
        PackageFormState::INCLUSIONS.".item-{$porter->id}.selected" => true,
    ] as $field => $value) {
        $form->set("data.{$field}", $value);
    }

    // Hotel 45 × 10 days + transport 100; the excluded porter adds nothing.
    $form->assertSee('USD 550.00')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Package::query()->sole()->sales_price)->toBe(80000);
});
