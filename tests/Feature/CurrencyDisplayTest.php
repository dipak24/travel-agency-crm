<?php

use App\Filament\Tenant\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Tenant\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Tenant\Resources\InvoiceResource\RelationManagers\PaymentsRelationManager;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * @return array{0: TenantUser, 1: Invoice}
 */
function currencyInvoice(): array
{
    $tenant = Tenant::factory()->create(['name' => 'Northwind', 'slug' => 'northwind', 'currency' => 'AUD']);
    app(TenantContext::class)->set($tenant);

    $owner = TenantUser::factory()->create(['tenant_id' => $tenant->id]);
    $role = Role::query()->create(['name' => 'Billing', 'guard_name' => 'tenant', 'team_id' => $tenant->id]);
    $role->givePermissionTo(collect(['view invoices', 'create invoices', 'update invoices'])
        ->map(fn (string $name): Permission => Permission::findOrCreate($name, 'tenant')));
    $owner->assignRole($role);
    Filament::setCurrentPanel('tenant');

    $invoice = Invoice::query()->create(['customer_id' => Customer::factory()->create()->id, 'amount' => 10000, 'tax' => 0, 'discount' => 0, 'total' => 10000, 'status' => 'issued']);

    return [$owner, $invoice];
}

test('an invoice created without a currency takes the tenant currency', function () {
    [, $invoice] = currencyInvoice();

    expect($invoice->currency)->toBe('AUD')
        ->and($invoice->fresh()->currency)->toBe('AUD');
});

test('money columns show the currency code', function () {
    [$owner] = currencyInvoice();

    Livewire::actingAs($owner, 'tenant')->test(ListInvoices::class)->assertSee('AUD 100.00');
});

test('money inputs show the currency code as their prefix', function () {
    [$owner, $invoice] = currencyInvoice();

    Livewire::actingAs($owner, 'tenant')->test(EditInvoice::class, ['record' => $invoice->getKey()])
        ->assertFormFieldExists('total', fn ($field): bool => $field->getPrefixLabel() === 'AUD');
});

test('recording a payment from an invoice pre-fills the balance in whole currency units', function () {
    [$owner, $invoice] = currencyInvoice();

    Livewire::actingAs($owner, 'tenant')
        ->test(PaymentsRelationManager::class, ['ownerRecord' => $invoice, 'pageClass' => EditInvoice::class])
        ->mountAction(TestAction::make('create')->table())
        ->assertSchemaStateSet(['amount' => 100.0, 'currency' => 'AUD']);
});
