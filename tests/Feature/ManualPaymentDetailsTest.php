<?php

use App\Filament\Tenant\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Tenant\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\TenantUser;
use App\Notifications\ManualPaymentDetails;
use App\Services\ManualPaymentLinks;
use App\Support\TenantContext;
use Database\Seeders\PermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function manualPayTenant(string $slug = 'northwind-travel'): Tenant
{
    $tenant = Tenant::factory()->create(['name' => str($slug)->headline()->toString(), 'slug' => $slug]);
    app(TenantContext::class)->set($tenant);

    return $tenant;
}

function manualPayInvoice(array $overrides = []): Invoice
{
    $customer = Customer::factory()->create();
    $booking = Booking::query()->create(['customer_id' => $customer->id, 'trip_name' => 'Manaslu Circuit']);

    return Invoice::query()->create([
        'booking_id' => $booking->id,
        'customer_id' => $customer->id,
        'amount' => 60000,
        'total' => 60000,
        'currency' => 'USD',
        'status' => 'issued',
        ...$overrides,
    ]);
}

test('an invoice link shows the amount due, the reference and only active methods that fit its currency', function () {
    $tenant = manualPayTenant();
    TenantPaymentMethod::factory()->create(['title' => 'Any currency account']);
    TenantPaymentMethod::factory()->create(['title' => 'Dollar account', 'currency' => 'USD']);
    TenantPaymentMethod::factory()->create(['title' => 'Rupee account', 'currency' => 'NPR']);
    TenantPaymentMethod::factory()->inactive()->create(['title' => 'Closed account']);
    $invoice = manualPayInvoice();

    $this->get(app(ManualPaymentLinks::class)->url($tenant, $invoice))
        ->assertOk()
        ->assertSee('USD 600.00')
        ->assertSee($invoice->invoice_no)
        ->assertSee('Any currency account')
        ->assertSee('Dollar account')
        ->assertDontSee('Rupee account')
        ->assertDontSee('Closed account');
});

test('a general link lists the agency\'s methods and never another agency\'s', function () {
    manualPayTenant('other-travel');
    TenantPaymentMethod::factory()->create(['title' => 'Other agency account']);
    $tenant = manualPayTenant();
    TenantPaymentMethod::factory()->create([
        'title' => 'Our account',
        'currency' => 'NPR',
        'details' => [['label' => 'Account number', 'value' => '00123456'], ['label' => 'Branch', 'value' => null]],
    ]);
    app(TenantContext::class)->clear();

    $this->get(app(ManualPaymentLinks::class)->url($tenant))
        ->assertOk()
        ->assertSee('Our account')
        ->assertSee('00123456')
        ->assertDontSee('Branch')
        ->assertDontSee('Other agency account')
        ->assertDontSee('Amount due');
});

test('an unsigned, altered or expired link is refused', function () {
    $tenant = manualPayTenant();
    $other = manualPayTenant('other-travel');
    $links = app(ManualPaymentLinks::class);
    $url = $links->url($tenant, days: 3);

    $this->get(strtok($url, '?'))->assertForbidden();
    $this->get(str_replace("/payment-details/{$tenant->id}", "/payment-details/{$other->id}", $url))->assertForbidden();

    $this->travel(4)->days();

    $this->get($url)->assertForbidden();
});

test('a link cannot pair one agency with another agency\'s invoice', function () {
    $other = manualPayTenant('other-travel');
    $foreignInvoice = manualPayInvoice();
    $tenant = manualPayTenant();

    $this->get(app(ManualPaymentLinks::class)->url($tenant, $foreignInvoice))->assertNotFound();
});

test('staff can email the bank details for an invoice without any online gateway', function () {
    Notification::fake();
    $tenant = manualPayTenant();
    (new PermissionSeeder)->run();
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create(['tenant_id' => $tenant->id]);
    $owner->assignRole(Role::firstOrCreate(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $tenant->id]));
    TenantPaymentMethod::factory()->create();
    $invoice = manualPayInvoice();
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')
        ->test(ListInvoices::class)
        ->callAction(TestAction::make('emailPaymentDetails')->table($invoice));

    Notification::assertSentTo($invoice->customer, ManualPaymentDetails::class, function (ManualPaymentDetails $notification) use ($invoice): bool {
        return str_contains($notification->url, "/payment-details/{$invoice->tenant_id}/{$invoice->id}")
            && str_contains($notification->toMail($invoice->customer)->viewData['html'], 'USD 600.00');
    });
});

test('the payment methods page finds a customer by full name when emailing the details', function () {
    $tenant = manualPayTenant();
    (new PermissionSeeder)->run();
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create(['tenant_id' => $tenant->id]);
    $owner->assignRole(Role::firstOrCreate(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $tenant->id]));
    TenantPaymentMethod::factory()->create();
    $customer = Customer::factory()->create(['full_name' => 'Anjali Gurung']);
    Filament::setCurrentPanel('tenant');

    $page = Livewire::actingAs($owner, 'tenant')->test(ListPaymentMethods::class)
        ->mountAction('emailPaymentDetails');

    $select = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getFlatFields()['customer_id'];

    expect($select->getSearchResults('Anjali'))->toBe([$customer->id => 'Anjali Gurung']);
});
