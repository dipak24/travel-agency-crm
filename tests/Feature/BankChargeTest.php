<?php

use App\Filament\Tenant\Pages\PaymentGateways;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\TenantPaymentGateway;
use App\Models\TenantUser;
use App\Services\PaymentGateways\BankCharges;
use App\Services\PaymentGateways\PayPalGateway;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->tenant = Tenant::factory()->create(['name' => 'Northwind Travel', 'slug' => 'northwind-travel']);
    app(TenantContext::class)->set($this->tenant);
    $this->invoice = Invoice::query()->create([
        'customer_id' => Customer::factory()->create()->id,
        'amount' => 100000, 'total' => 100000, 'currency' => 'USD', 'status' => 'issued',
    ]);
});

function bankChargePaypal(float $percent): TenantPaymentGateway
{
    return TenantPaymentGateway::query()->create([
        'gateway' => 'paypal',
        'enabled' => true,
        'bank_charge_percent' => $percent,
        'credentials' => ['mode' => 'sandbox', 'client_id' => 'id', 'client_secret' => 'secret'],
    ]);
}

test('paypal is charged the amount plus the bank charge, and the invoice is credited the amount only', function () {
    bankChargePaypal(4);
    Http::fake([
        '*/v1/oauth2/token' => Http::response(['access_token' => 'token'], 200),
        '*/v2/checkout/orders/ORDER1' => Http::response(['status' => 'APPROVED', 'purchase_units' => [['custom_id' => "{$this->invoice->id}:4000", 'amount' => ['value' => '1040.00']]]]),
        '*/v2/checkout/orders/ORDER1/capture' => Http::response([
            'status' => 'COMPLETED',
            'purchase_units' => [['payments' => ['captures' => [[
                'id' => 'CAPTURE1',
                'custom_id' => "{$this->invoice->id}:4000",
                'amount' => ['value' => '1040.00', 'currency_code' => 'USD'],
            ]]]]],
        ], 201),
        '*/v2/checkout/orders' => Http::response(['links' => [['rel' => 'approve', 'href' => 'https://paypal.test/approve']]], 201),
    ]);
    $gateway = app(PayPalGateway::class);
    $charge = app(BankCharges::class)->quote($this->tenant->id, 'paypal', 100000)['charge'];

    $gateway->startCheckout($this->invoice, 100000, 'https://app.test/return', $charge);
    $gateway->handleReturn(Request::create('/return?token=ORDER1'), $this->invoice);

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/v2/checkout/orders')
        && $request['purchase_units'][0]['amount']['value'] === '1040.00'
        && $request['purchase_units'][0]['custom_id'] === "{$this->invoice->id}:4000");
    $payment = Payment::query()->sole();
    expect($payment->amount)->toBe(100000)
        ->and($payment->bank_charge_amount)->toBe(4000)
        ->and($this->invoice->refresh()->status)->toBe('paid')
        ->and($this->invoice->balanceDue())->toBe(0);
});

test('no bank charge is added unless a percentage is set', function () {
    bankChargePaypal(0);

    expect(app(BankCharges::class)->quote($this->tenant->id, 'paypal', 100000)['charge'])->toBe(0)
        ->and(app(BankCharges::class)->payLabel($this->invoice, app(PayPalGateway::class), 100000))->toBe('Pay USD 1,000.00 via PayPal');
});

test('the pay button states the total and the charge included in it', function () {
    bankChargePaypal(3.5);

    expect(app(BankCharges::class)->payLabel($this->invoice, app(PayPalGateway::class), 100000))
        ->toBe('Pay USD 1,035.00 via PayPal (includes 3.5% bank charge USD 35.00)');
});

test('the charge and customer message are saved beside, not inside, the encrypted credentials', function () {
    $owner = TenantUser::factory()->create(['tenant_id' => $this->tenant->id]);
    $owner->assignRole(Role::query()->create(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $this->tenant->id]));

    Livewire::actingAs($owner, 'tenant')->test(PaymentGateways::class)
        ->set('payLaterData.enabled', true)
        ->set('payLaterData.customer_message', 'Pay at our office.')
        ->call('savePayLater')
        ->set('paypalData.enabled', false)
        ->set('paypalData.bank_charge_percent', 4)
        ->call('savePaypal')
        ->assertHasNoErrors();

    $paypal = TenantPaymentGateway::query()->where('gateway', 'paypal')->sole();

    expect((float) $paypal->bank_charge_percent)->toBe(4.0)
        ->and($paypal->credentials)->not->toHaveKey('bank_charge_percent')
        ->and(TenantPaymentGateway::query()->where('gateway', 'pay_later')->sole()->customer_message)->toBe('Pay at our office.');
});
