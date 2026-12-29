<?php

use App\Filament\Tenant\Resources\CustomerResource;
use App\Filament\Tenant\Resources\CustomerResource\Pages\EditCustomer;
use App\Filament\Tenant\Resources\PackageResource;
use App\Filament\Tenant\Resources\PackageResource\PackageFormState;
use App\Filament\Tenant\Resources\PackageResource\Pages\CreatePackage;
use App\Filament\Tenant\Resources\PackageResource\Pages\EditPackage;
use App\Filament\Tenant\Resources\PackageResource\Pages\ListPackages;
use App\Models\Country;
use App\Models\Customer;
use App\Models\IncludeExclude;
use App\Models\Package;
use App\Models\Tenant;
use App\Models\TenantUser;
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
    $this->owner = TenantUser::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $this->tenant->id)->firstOrFail());
    Filament::setCurrentPanel('tenant');
});

test('save and continue creates the package once and walks through the tabs', function () {
    $hotel = IncludeExclude::factory()->create(['title' => 'Hotel', 'type' => 'include']);

    $create = Livewire::actingAs($this->owner, 'tenant')->test(CreatePackage::class)
        ->set('data.name', 'Annapurna Circuit')
        ->set('data.slug', 'annapurna-circuit')
        ->set('data.duration_days', 15)
        ->call('saveAndContinue', null)
        ->assertHasNoFormErrors();

    $package = Package::query()->sole();
    $create->assertRedirect(PackageResource::getUrl('edit', ['record' => $package, 'tab' => 'inclusions']));

    Livewire::actingAs($this->owner, 'tenant')->test(EditPackage::class, ['record' => $package->getRouteKey()])
        ->set('data.'.PackageFormState::INCLUSIONS.".item-{$hotel->id}.selected", true)
        ->call('saveAndContinue', 'inclusions')
        ->assertRedirect(PackageResource::getUrl('edit', ['record' => $package, 'tab' => 'pricing']));

    Livewire::actingAs($this->owner, 'tenant')->test(EditPackage::class, ['record' => $package->getRouteKey()])
        ->call('saveAndContinue', 'services')
        ->assertRedirect(PackageResource::getUrl('edit', ['record' => $package, 'tab' => 'services']));

    expect(Package::query()->count())->toBe(1)
        ->and($package->includeExcludeItems()->pluck('include_exclude_id')->all())->toBe([$hotel->id]);
});

test('invalid data is not saved and the page stays open', function () {
    Livewire::actingAs($this->owner, 'tenant')->test(CreatePackage::class)
        ->set('data.status', 'published')
        ->call('saveAndContinue', null)
        ->assertHasFormErrors(['name' => 'required', 'sales_price' => 'required'])
        ->assertNoRedirect();

    expect(Package::query()->count())->toBe(0);
});

test('save and exit saves an existing package and returns to the list', function () {
    $package = Package::factory()->create();

    Livewire::actingAs($this->owner, 'tenant')->test(EditPackage::class, ['record' => $package->getRouteKey()])
        ->set('data.name', 'Langtang Valley')
        ->call('save')
        ->assertRedirect(PackageResource::getUrl('index'));

    expect($package->refresh()->name)->toBe('Langtang Valley');
});

test('the edit page offers both buttons and opens the tab it is sent to', function () {
    $package = Package::factory()->create();

    $this->actingAsStaff($this->owner)
        ->get("/tenant/packages/{$package->getRouteKey()}/edit?tab=services")
        ->assertOk()
        ->assertSee('Save &amp; continue', false)
        ->assertSee('Save &amp; exit', false)
        ->assertSee('Save &amp; create another', false)
        ->assertSee('activeTab: 4', false);
});

test('a package without a selling price cannot be published from the list', function () {
    $package = Package::factory()->create(['status' => 'draft', 'sales_price' => 0]);

    Livewire::actingAs($this->owner, 'tenant')->test(ListPackages::class)
        ->callAction(TestAction::make('publish')->table($package));

    expect($package->refresh()->status)->toBe('draft');
});

test('save and create another saves and opens an empty form', function () {
    $package = Package::factory()->create();

    Livewire::actingAs($this->owner, 'tenant')->test(EditPackage::class, ['record' => $package->getRouteKey()])
        ->call('saveAndCreateAnother')
        ->assertRedirect(PackageResource::getUrl('create'));
});

test('the duration must be a whole number of days, one or more', function (string $days) {
    Livewire::actingAs($this->owner, 'tenant')->test(CreatePackage::class)
        ->set('data.duration_days', $days)
        ->call('create')
        ->assertHasFormErrors(['duration_days']);
})->with(['-1', '0', '1.5', '366']);

test('the customer form has the same buttons and walks through its tabs', function () {
    $customer = Customer::factory()->create(['nationality_id' => Country::query()->value('id')]);

    Livewire::actingAs($this->owner, 'tenant')->test(EditCustomer::class, ['record' => $customer->getRouteKey()])
        ->call('saveAndContinue', 'profile')
        ->assertHasNoFormErrors()
        ->assertRedirect(CustomerResource::getUrl('edit', ['record' => $customer, 'tab' => 'contact']));
});
