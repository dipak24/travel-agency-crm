<?php

use App\Enums\CustomerSpecialDateType;
use App\Filament\Tenant\Resources\CustomerResource\Pages\CreateCustomer;
use App\Filament\Tenant\Resources\CustomerResource\Pages\EditCustomer;
use App\Models\Country;
use App\Models\Customer;
use App\Models\CustomerEmergencyContact;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\PhoneNumber;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed();

    $tenant = Tenant::query()->where('slug', 'demo-travel')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    Filament::setCurrentPanel('tenant');

    $this->owner = TenantUser::factory()->create();
    $this->owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $tenant->id)->firstOrFail());

    $this->nepal = Country::query()->where('iso2', 'NP')->value('id');
    $this->germany = Country::query()->where('iso2', 'DE')->value('id');
});

/**
 * @param  array<string, mixed>  $data
 */
function editCustomer(TenantUser $owner, Customer $customer, array $data): Testable
{
    $test = Livewire::actingAs($owner, 'tenant')->test(EditCustomer::class, ['record' => $customer->getKey()]);

    foreach ($data as $key => $value) {
        $test->set("data.{$key}", $value);
    }

    return $test->call('save');
}

test('phone numbers are stored as an E.164 dial code and national digits', function () {
    expect(PhoneNumber::from('977', '986-047 2487')?->format())->toBe('+977 9860472487')
        ->and(PhoneNumber::from('+44', '07700 900123')?->e164())->toBe('+447700900123')
        ->and(PhoneNumber::from('+39', '06 1234 5678')?->number)->toBe('0612345678')
        ->and(PhoneNumber::from(null, '9860472487'))->toBeNull()
        ->and(PhoneNumber::from('+977', ''))->toBeNull();
});

test('changing a number drops its verified flag and clearing it drops the dial code', function () {
    $customer = Customer::factory()->create();
    $customer->forceFill(['mobile_is_verified' => true])->save();

    $customer->update(['mobile_number' => $customer->mobile_number]);

    expect($customer->fresh()->mobile_is_verified)->toBeTrue();

    $customer->update(['mobile_number' => '9811111111']);

    expect($customer->fresh()->mobile_is_verified)->toBeFalse();

    $customer->update(['mobile_number' => null]);

    expect($customer->fresh()->mobile_dial_code)->toBeNull();
});

test('the nationality preselects the dial code without overwriting a saved number', function () {
    $test = Livewire::actingAs($this->owner, 'tenant')->test(CreateCustomer::class)
        ->set('data.nationality_id', $this->nepal)
        ->assertSet('data.mobile_dial_code', '+977')
        ->assertSet('data.whatsapp_dial_code', '+977');

    $test->set('data.nationality_id', $this->germany)->assertSet('data.mobile_dial_code', '+49');

    $customer = Customer::factory()->create(['nationality_id' => $this->nepal]);

    Livewire::actingAs($this->owner, 'tenant')->test(EditCustomer::class, ['record' => $customer->getKey()])
        ->set('data.nationality_id', $this->germany)
        ->assertSet('data.mobile_dial_code', '+977');
});

test('two customers cannot share a mobile number, however it is typed', function () {
    Customer::factory()->create(['mobile_dial_code' => '+977', 'mobile_number' => '9860472487']);
    $customer = Customer::factory()->create(['nationality_id' => $this->nepal]);

    editCustomer($this->owner, $customer, ['mobile_dial_code' => '+977', 'mobile_number' => '98604-72487'])
        ->assertHasFormErrors(['mobile_number']);

    editCustomer($this->owner, $customer, ['mobile_dial_code' => '+49', 'mobile_number' => '9860472487'])
        ->assertHasNoFormErrors();
});

test('a number needs a dial code and only digits', function () {
    $customer = Customer::factory()->create(['nationality_id' => $this->nepal]);

    editCustomer($this->owner, $customer, ['mobile_dial_code' => null, 'mobile_number' => '9860472487'])
        ->assertHasFormErrors(['mobile_dial_code']);

    editCustomer($this->owner, $customer, ['mobile_number' => 'call me'])
        ->assertHasFormErrors(['mobile_number']);
});

test('a customer with emergency contacts always has exactly one primary', function () {
    $customer = Customer::factory()->create();
    $primaryNames = fn (): array => $customer->emergencyContacts()->where('is_primary', true)->pluck('full_name')->all();

    $first = $customer->emergencyContacts()->create(['full_name' => 'First', 'mobile_dial_code' => '+977', 'mobile_number' => '9800000001']);
    $second = $customer->emergencyContacts()->create(['full_name' => 'Second', 'mobile_dial_code' => '+977', 'mobile_number' => '9800000002']);

    expect($primaryNames())->toBe(['First']);

    $second->update(['is_primary' => true]);

    expect($primaryNames())->toBe(['Second']);

    $second->delete();

    expect($primaryNames())->toBe(['First']);

    $first->fresh()->update(['is_primary' => false]);

    expect($primaryNames())->toBe(['First']);
});

test('staff can add emergency contacts and choose the primary one', function () {
    $customer = Customer::factory()->create(['nationality_id' => $this->nepal]);
    $contact = ['relationship' => null, 'mobile_dial_code' => '+977', 'mobile_number' => '9800000001'];

    editCustomer($this->owner, $customer, ['emergencyContacts' => [
        'first' => [...$contact, 'full_name' => 'Ram Thapa', 'is_primary' => false],
        'second' => [...$contact, 'full_name' => 'Sita Rai', 'is_primary' => true],
    ]])->assertHasNoFormErrors();

    expect(CustomerEmergencyContact::query()->where('is_primary', true)->pluck('full_name')->all())->toBe(['Sita Rai'])
        ->and($customer->emergencyContacts()->count())->toBe(2);
});

test('an anniversary cannot be in the future, but another occasion can', function (CustomerSpecialDateType $type, bool $allowed) {
    $customer = Customer::factory()->create(['nationality_id' => $this->nepal]);

    $test = editCustomer($this->owner, $customer, ['specialDates' => [
        'first' => ['type' => $type->value, 'label' => 'Occasion', 'date' => now()->addMonth()->toDateString(), 'remind' => false],
    ]]);

    $allowed ? $test->assertHasNoFormErrors() : $test->assertHasFormErrors(['specialDates.first.date']);
})->with([
    'wedding anniversary' => [CustomerSpecialDateType::WeddingAnniversary, false],
    'travel anniversary' => [CustomerSpecialDateType::TravelAnniversary, false],
    'other' => [CustomerSpecialDateType::Other, true],
]);

test('only the offered reminder lead times are accepted', function (mixed $days, bool $allowed) {
    $customer = Customer::factory()->create(['nationality_id' => $this->nepal]);

    $test = editCustomer($this->owner, $customer, ['specialDates' => [
        'first' => ['type' => CustomerSpecialDateType::WeddingAnniversary->value, 'date' => '2015-06-20', 'remind' => true, 'remind_days_before' => $days],
    ]]);

    $allowed ? $test->assertHasNoFormErrors() : $test->assertHasFormErrors(['specialDates.first.remind_days_before']);
})->with([[2, true], [15, true], [3, false], [-2, false], [null, false]]);

test('notes and preference texts are limited to 500 characters', function () {
    $customer = Customer::factory()->create(['nationality_id' => $this->nepal]);
    $fields = ['notes', 'dietary_preferences', 'special_requirements'];

    editCustomer($this->owner, $customer, array_fill_keys($fields, str_repeat('a', 501)))
        ->assertHasFormErrors(array_fill_keys($fields, 'max'));

    editCustomer($this->owner, $customer, array_fill_keys($fields, str_repeat('a', 500)))
        ->assertHasNoFormErrors();
});

test('the public inquiry API rejects an unknown dial code', function () {
    app(TenantContext::class)->clear();

    $this->postJson('/api/v1/inquiries?tenant=demo-travel', [
        'full_name' => 'Asha Gurung', 'email' => 'asha@example.com', 'mobile_dial_code' => '+000', 'mobile_number' => '9800000000',
    ])->assertJsonValidationErrors('mobile_dial_code');
});

test('the country of residence preselects the dial code', function () {
    Livewire::actingAs($this->owner, 'tenant')->test(CreateCustomer::class)
        ->set('data.nationality_id', $this->nepal)
        ->set('data.country_of_residence_id', $this->germany)
        ->assertSet('data.mobile_dial_code', '+49')
        ->assertSet('data.whatsapp_dial_code', '+49');
});
