<?php

use App\Filament\Tenant\Pages\PaymentGateways;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantPaymentGateway;
use App\Models\TenantUser;
use App\Services\PaymentGateways\HblGateway;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->tenant = Tenant::factory()->create(['name' => 'Northwind Travel', 'slug' => 'northwind-travel']);
    app(TenantContext::class)->set($this->tenant);
});

test('hbl is offered only on invoices in the agency\'s card payment currency', function (?string $chosen, string $invoiceCurrency, bool $offered) {
    TenantPaymentGateway::query()->create([
        'tenant_id' => $this->tenant->id,
        'gateway' => 'hbl',
        'enabled' => true,
        'credentials' => array_fill_keys(HblGateway::requiredCredentialKeys(), 'value') + array_filter(['currency' => $chosen]),
    ]);
    $invoice = new Invoice(['currency' => $invoiceCurrency]);
    $invoice->tenant_id = $this->tenant->id;

    expect(app(HblGateway::class)->isEnabledFor($invoice))->toBe($offered);
})->with([
    'nothing chosen, USD invoice' => [null, 'USD', true],
    'nothing chosen, NPR invoice' => [null, 'NPR', false],
    'USD chosen, NPR invoice' => ['USD', 'NPR', false],
    'NPR chosen, NPR invoice' => ['NPR', 'NPR', true],
    'NPR chosen, USD invoice' => ['NPR', 'USD', false],
]);

test('the card payment currency starts as USD and a tenant owner can change it to NPR', function () {
    $owner = TenantUser::factory()->create(['tenant_id' => $this->tenant->id]);
    $owner->assignRole(Role::firstOrCreate(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $this->tenant->id]));
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test(PaymentGateways::class)
        ->assertSet('hblData.currency', 'USD')
        ->set('hblData.currency', 'NPR')
        ->call('saveHbl')
        ->assertHasNoFormErrors([], 'hblForm');

    expect(TenantPaymentGateway::query()->where('gateway', 'hbl')->sole()->credentials['currency'])->toBe('NPR');
});

test('a currency HBL does not take is refused', function () {
    $owner = TenantUser::factory()->create(['tenant_id' => $this->tenant->id]);
    $owner->assignRole(Role::firstOrCreate(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $this->tenant->id]));
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test(PaymentGateways::class)
        ->set('hblData.currency', 'EUR')
        ->call('saveHbl')
        ->assertHasFormErrors(['currency'], 'hblForm');
});
