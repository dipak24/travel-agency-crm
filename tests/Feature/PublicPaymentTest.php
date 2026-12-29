<?php

use App\Http\Controllers\Payments\PublicPaymentController;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\GiftVoucher;
use App\Models\Invoice;
use App\Models\PromoCode;
use App\Models\Tenant;
use App\Models\TenantPaymentGateway;
use App\Services\InvoicePaymentLinks;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

function publicPayTenant(string $name, string $slug): Tenant
{
    return Tenant::factory()->create(['name' => $name, 'slug' => $slug]);
}

function publicPayInvoice(Customer $customer, array $overrides = []): Invoice
{
    $booking = Booking::query()->create(['customer_id' => $customer->id, 'trip_name' => 'Manaslu Circuit']);

    return Invoice::query()->create(array_merge([
        'booking_id' => $booking->id,
        'customer_id' => $customer->id,
        'amount' => 60000,
        'total' => 60000,
        'currency' => 'USD',
        'status' => 'issued',
    ], $overrides));
}

test('the public pay page is not reachable without a valid signature', function () {
    $tenant = publicPayTenant('Northwind Travel', 'northwind-travel');
    app(TenantContext::class)->set($tenant);
    $customer = Customer::factory()->create();
    $invoice = publicPayInvoice($customer);

    $this->get("/pay/{$invoice->id}")->assertForbidden();
});

test('a validly signed public pay link shows the invoice and only enabled gateways', function () {
    $tenant = publicPayTenant('Northwind Travel', 'northwind-travel');
    app(TenantContext::class)->set($tenant);
    $customer = Customer::factory()->create();
    $invoice = publicPayInvoice($customer, ['total' => 50000]);

    $url = URL::temporarySignedRoute('public.pay.show', now()->addDays(14), ['invoice' => $invoice->id]);

    $this->get($url)
        ->assertOk()
        ->assertSee($invoice->invoice_no)
        ->assertSee('No online payment methods');

    TenantPaymentGateway::query()->create([
        'tenant_id' => $tenant->id,
        'gateway' => 'paypal',
        'enabled' => true,
        'credentials' => ['mode' => 'sandbox', 'client_id' => 'id', 'client_secret' => 'secret', 'webhook_id' => 'wh'],
    ]);

    $this->get($url)
        ->assertOk()
        ->assertSee('Pay USD 500.00 via PayPal');
});

test('pay later is only offered on the booking pages\' payment redirect, never on a staff payment link', function () {
    $tenant = publicPayTenant('Northwind Travel', 'northwind-travel');
    app(TenantContext::class)->set($tenant);
    $invoice = publicPayInvoice(Customer::factory()->create(), ['total' => 50000]);
    TenantPaymentGateway::query()->create(['tenant_id' => $tenant->id, 'gateway' => 'pay_later', 'enabled' => true]);

    $this->get(app(InvoicePaymentLinks::class)->url($invoice))
        ->assertOk()
        ->assertDontSee('Continue with Pay Later');

    $this->get(app(InvoicePaymentLinks::class)->url($invoice, offerPayLater: true))
        ->assertOk()
        ->assertSee('Continue with Pay Later');
});

test('a signed public pay link past its expiry is refused', function () {
    $tenant = publicPayTenant('Northwind Travel', 'northwind-travel');
    app(TenantContext::class)->set($tenant);
    $customer = Customer::factory()->create();
    $invoice = publicPayInvoice($customer);

    $url = URL::temporarySignedRoute('public.pay.show', now()->subDay(), ['invoice' => $invoice->id]);

    $this->get($url)->assertForbidden();
});

test('starting a public checkout redirects to the gateway and works without any login', function () {
    $tenant = publicPayTenant('Northwind Travel', 'northwind-travel');
    app(TenantContext::class)->set($tenant);
    TenantPaymentGateway::query()->create([
        'tenant_id' => $tenant->id,
        'gateway' => 'paypal',
        'enabled' => true,
        'credentials' => ['mode' => 'sandbox', 'client_id' => 'id', 'client_secret' => 'secret', 'webhook_id' => 'wh'],
    ]);
    $customer = Customer::factory()->create();
    $invoice = publicPayInvoice($customer, ['total' => 50000]);

    $startUrl = URL::temporarySignedRoute('public.pay.start', now()->addMinutes(30), ['gateway' => 'paypal', 'invoice' => $invoice->id]);

    Http::fake([
        '*/v1/oauth2/token' => Http::response(['access_token' => 'token-123'], 200),
        '*/v2/checkout/orders' => Http::response([
            'id' => 'ORDER123',
            'links' => [['rel' => 'approve', 'href' => 'https://sandbox.paypal.com/checkoutnow?token=ORDER123']],
        ], 201),
    ]);

    $this->get($startUrl)->assertRedirect('https://sandbox.paypal.com/checkoutnow?token=ORDER123');
});

test('the public checkout start route is rate limited', function () {
    $tenant = publicPayTenant('Northwind Travel', 'northwind-travel');
    app(TenantContext::class)->set($tenant);
    TenantPaymentGateway::query()->create([
        'tenant_id' => $tenant->id,
        'gateway' => 'paypal',
        'enabled' => true,
        'credentials' => ['mode' => 'sandbox', 'client_id' => 'id', 'client_secret' => 'secret', 'webhook_id' => 'wh'],
    ]);
    $customer = Customer::factory()->create();
    $invoice = publicPayInvoice($customer, ['total' => 50000]);

    $startUrl = URL::temporarySignedRoute('public.pay.start', now()->addMinutes(30), ['gateway' => 'paypal', 'invoice' => $invoice->id]);

    Http::fake([
        '*/v1/oauth2/token' => Http::response(['access_token' => 'token-123'], 200),
        '*/v2/checkout/orders' => Http::response([
            'id' => 'ORDER123',
            'links' => [['rel' => 'approve', 'href' => 'https://sandbox.paypal.com/checkoutnow?token=ORDER123']],
        ], 201),
    ]);

    for ($i = 0; $i < 20; $i++) {
        $this->get($startUrl)->assertRedirect('https://sandbox.paypal.com/checkoutnow?token=ORDER123');
    }

    $this->get($startUrl)->assertStatus(429);
});

test('the public return page reflects success, pending, and failure without needing a login', function () {
    $tenant = publicPayTenant('Northwind Travel', 'northwind-travel');
    app(TenantContext::class)->set($tenant);
    TenantPaymentGateway::query()->create([
        'tenant_id' => $tenant->id,
        'gateway' => 'hbl',
        'enabled' => true,
        'credentials' => ['mode' => 'uat', 'office_id' => '1', 'api_key' => 'k'],
    ]);
    $customer = Customer::factory()->create();
    $invoice = publicPayInvoice($customer, ['total' => 50000]);

    $this->get(route('public.pay.return', ['gateway' => 'hbl', 'invoice' => $invoice->id, 'key' => PublicPaymentController::returnKey($invoice->id)]).'&status=failed&orderNo=X')
        ->assertRedirect()
        ->assertSessionHas('payment_error');

    $this->get(route('public.pay.return', ['gateway' => 'hbl', 'invoice' => $invoice->id, 'key' => PublicPaymentController::returnKey($invoice->id)]).'&status=success&orderNo=NOTFOUNDYET')
        ->assertRedirect()
        ->assertSessionHas('payment_pending');
});

test('the public pay page shows the trip, the invoice lines, what was already paid and who is being paid', function () {
    $tenant = publicPayTenant('Northwind Travel', 'northwind-travel');
    $tenant->update(['address' => 'Thamel, Kathmandu', 'phone_dial_code' => '+977', 'phone_number' => '14000000', 'contact_email' => 'accounts@northwind.test']);
    app(TenantContext::class)->set($tenant);
    $customer = Customer::factory()->create(['full_name' => 'Asha Gurung']);
    $booking = Booking::query()->create([
        'customer_id' => $customer->id, 'trip_name' => 'Everest Base Camp Trek', 'pax_count' => 2,
        'start_date' => '2026-11-10', 'end_date' => '2026-11-23', 'duration_days' => 14,
    ]);
    $invoice = Invoice::query()->create([
        'booking_id' => $booking->id, 'customer_id' => $customer->id,
        'amount' => 280000, 'total' => 280000, 'currency' => 'USD', 'status' => 'partially_paid', 'due_date' => '2026-10-20',
    ]);
    $invoice->items()->create(['description' => 'Package price (1,400.00 × 2 people)', 'qty' => 1, 'unit_price' => 280000, 'total' => 280000]);
    $invoice->payments()->create(['amount' => 80000, 'currency' => 'USD', 'method' => 'bank_transfer', 'type' => 'installment', 'status' => 'completed', 'paid_at' => '2026-09-20', 'transaction_ref' => 'DEP-1']);

    $url = URL::temporarySignedRoute('public.pay.show', now()->addDays(14), ['invoice' => $invoice->id]);

    $this->get($url)
        ->assertOk()
        ->assertSeeInOrder(['Amount due', 'USD 2,000.00', 'Trip details', 'Everest Base Camp Trek', 'Tue, 10 Nov 2026', 'Mon, 23 Nov 2026', '14 days / 13 nights', '2 people'])
        ->assertSee('Package price (1,400.00 × 2 people)')
        ->assertSee('Bank Transfer')
        ->assertSee('Pay to')
        ->assertSee('Thamel, Kathmandu')
        ->assertSee('accounts@northwind.test')
        ->assertSee('valid until');
});

test('choosing pay later needs no amount choice, even when the full amount is switched off', function () {
    $tenant = publicPayTenant('Northwind Travel', 'northwind-travel');
    app(TenantContext::class)->set($tenant);
    $invoice = publicPayInvoice(Customer::factory()->create(), [
        'payment_options' => ['partial' => true, 'percents' => [50], 'minimum_percent' => 25, 'allow_full' => false],
    ]);
    TenantPaymentGateway::query()->create(['tenant_id' => $tenant->id, 'gateway' => 'pay_later', 'enabled' => true]);

    $this->get(app(InvoicePaymentLinks::class)->url($invoice, offerPayLater: true))
        ->assertOk()
        ->assertSee('id="amount-options" hidden', false)
        ->assertSeeInOrder(['Amount due later', 'USD 600.00', 'Continue with Pay Later'])
        ->assertDontSee('secure payment page');

    $this->get(URL::temporarySignedRoute('public.pay.start', now()->addMinutes(30), ['gateway' => 'pay_later', 'invoice' => $invoice->id]))
        ->assertRedirectContains("/pay/pay_later/{$invoice->id}/return")
        ->assertSessionMissing('payment_error');
});

test('a code covering the whole balance confirms the payment', function (string $kind) {
    $tenant = publicPayTenant('Northwind Travel', 'northwind-travel');
    app(TenantContext::class)->set($tenant);
    $invoice = publicPayInvoice(Customer::factory()->create());
    PromoCode::query()->create(['code' => 'FREE', 'discount_type' => 'percent', 'discount_value' => 100, 'is_active' => true]);
    GiftVoucher::query()->create(['code' => 'FREE', 'value' => 60000, 'currency' => 'USD', 'status' => 'unredeemed']);

    $response = $this->post(URL::temporarySignedRoute('public.pay.code', now()->addDay(), ['invoice' => $invoice->id]), ['kind' => $kind, 'code' => 'FREE'])
        ->assertSessionHas('payment_success', fn (string $message): bool => str_contains($message, 'Your payment is confirmed'));

    expect($invoice->refresh()->status)->toBe('paid');

    $this->get($response->headers->get('Location'))
        ->assertSee('Payment confirmed.')
        ->assertDontSee('id="pay"', false);
})->with(['promo', 'voucher']);

test('a first payment leaves out what has not happened yet', function () {
    $tenant = publicPayTenant('Northwind Travel', 'northwind-travel');
    app(TenantContext::class)->set($tenant);
    $invoice = publicPayInvoice(Customer::factory()->create());
    $url = URL::temporarySignedRoute('public.pay.show', now()->addDay(), ['invoice' => $invoice->id]);

    $this->get($url)
        ->assertOk()
        ->assertSee('Total payable now')
        ->assertDontSee('Previously paid')
        ->assertDontSee('Remaining balance')
        ->assertDontSee('Applicable tax')
        ->assertDontSee('Subtotal')
        ->assertDontSee('Balance due')
        ->assertSeeInOrder(['Invoice total', 'Due amount after this payment', 'USD 0.00']);

    $invoice->payments()->create(['amount' => 10000, 'currency' => 'USD', 'method' => 'cash', 'type' => 'installment', 'status' => 'completed']);

    $this->get($url)
        ->assertSee('Previously paid')
        ->assertSee('Remaining balance')
        ->assertSeeInOrder(['Invoice total', 'Previously paid', 'Due amount after this payment']);
});

test('the invoice shows what will still be due for each amount that can be chosen', function () {
    $tenant = publicPayTenant('Northwind Travel', 'northwind-travel');
    app(TenantContext::class)->set($tenant);
    $invoice = publicPayInvoice(Customer::factory()->create(), [
        'payment_options' => ['partial' => true, 'percents' => [50], 'minimum_percent' => 25, 'allow_full' => true],
    ]);

    $this->get(URL::temporarySignedRoute('public.pay.show', now()->addDay(), ['invoice' => $invoice->id]))
        ->assertOk()
        // 600.00 less 25%, 50% and the full amount.
        ->assertSeeInOrder(['Invoice total', 'USD 450.00', 'USD 300.00', 'USD 0.00']);
});
