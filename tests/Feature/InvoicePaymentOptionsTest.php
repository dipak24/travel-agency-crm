<?php

use App\Filament\Portal\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Filament\Tenant\Pages\WebsiteSettings;
use App\Filament\Tenant\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Tenant\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\GiftVoucher;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PromoCode;
use App\Models\PublicLeadPage;
use App\Models\Tenant;
use App\Models\TenantPaymentGateway;
use App\Models\TenantUser;
use App\Services\InvoicePaymentLinks;
use App\Services\InvoicePaymentOptions;
use App\Support\TenantContext;
use Database\Seeders\PermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->tenant = Tenant::factory()->create(['name' => 'Northwind Travel', 'slug' => 'northwind-travel', 'currency' => 'USD']);
    app(TenantContext::class)->set($this->tenant);
    $this->customer = Customer::factory()->create(['email' => 'traveller@example.com']);
});

function partialInvoice(array $overrides = [], int $paid = 0): Invoice
{
    $invoice = Invoice::query()->create([
        'customer_id' => test()->customer->id,
        'amount' => 200000, 'total' => 200000, 'currency' => 'USD', 'status' => 'issued',
        'payment_options' => ['partial' => true, 'percents' => [10, 25, 50, 75], 'minimum_percent' => 10, 'allow_full' => true],
        ...$overrides,
    ]);

    if ($paid > 0) {
        $invoice->payments()->create(['amount' => $paid, 'currency' => 'USD', 'method' => 'cash', 'type' => 'installment', 'status' => 'completed', 'paid_at' => now()]);
    }

    return $invoice->refresh();
}

function enableCardPayments(float $bankChargePercent = 0): void
{
    TenantPaymentGateway::query()->create([
        'gateway' => 'paypal', 'enabled' => true, 'bank_charge_percent' => $bankChargePercent, 'customer_message' => 'Card payments are processed by PayPal.',
        'credentials' => ['mode' => 'sandbox', 'client_id' => 'id', 'client_secret' => 'secret', 'webhook_id' => 'wh'],
    ]);
}

function payStartUrl(Invoice $invoice, int $percent): string
{
    return URL::temporarySignedRoute('public.pay.start', now()->addMinutes(30), ['gateway' => 'paypal', 'invoice' => $invoice->id, 'percent' => $percent]);
}

function fakePaypalOrder(): void
{
    Http::fake([
        '*/v1/oauth2/token' => Http::response(['access_token' => 'token'], 200),
        '*/v2/checkout/orders' => Http::response(['links' => [['rel' => 'approve', 'href' => 'https://paypal.test/approve']]], 201),
    ]);
}

function invoiceOwner(): TenantUser
{
    (new PermissionSeeder)->run();
    app(TenantContext::class)->set(test()->tenant);
    $owner = TenantUser::factory()->create(['tenant_id' => test()->tenant->id]);
    $owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', test()->tenant->id)->first()
        ?? Role::query()->create(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => test()->tenant->id]));
    Filament::setCurrentPanel('tenant');

    return $owner;
}

test('percentages are worked out on the remaining balance', function () {
    $choices = app(InvoicePaymentOptions::class)->choicesFor(partialInvoice(paid: 50000));

    expect($choices)->toBe([
        ['percent' => 10, 'amount' => 15000],
        ['percent' => 25, 'amount' => 37500],
        ['percent' => 50, 'amount' => 75000],
        ['percent' => 75, 'amount' => 112500],
        ['percent' => 100, 'amount' => 150000],
    ]);
});

test('the invoice options decide which percentages are offered', function (array $options, int $paid, array $expected) {
    $invoice = partialInvoice(['payment_options' => [...['partial' => true, 'percents' => [25, 50], 'minimum_percent' => 10, 'allow_full' => true], ...$options]], $paid);

    expect(app(InvoicePaymentOptions::class)->percentsFor($invoice))->toBe($expected);
})->with([
    'options below the minimum are hidden, the minimum is offered' => [['minimum_percent' => 30], 0, [30, 50, 100]],
    'partial payments off' => [['partial' => false], 0, [100]],
    'full payment off before anything is paid' => [['allow_full' => false], 0, [10, 25, 50]],
    'full payment off once part is paid' => [['allow_full' => false], 50000, [10, 25, 50, 100]],
]);

test('an invoice keeps the agency options it was issued with', function () {
    PublicLeadPage::query()->create(['booking_settings' => [...PublicLeadPage::BOOKING_DEFAULTS, 'deposit_percent' => 25, 'payment_options' => [50]]]);
    $draft = partialInvoice(['status' => 'draft', 'payment_options' => null]);
    expect($draft->payment_options)->toBeNull();

    $draft->update(['status' => 'issued']);
    PublicLeadPage::query()->sole()->update(['booking_settings' => PublicLeadPage::BOOKING_DEFAULTS]);

    expect(app(InvoicePaymentOptions::class)->percentsFor($draft->refresh()))->toBe([25, 50, 100]);
});

test('the payment page shows the balance, each offered amount and the charge on top', function () {
    enableCardPayments(4);
    PublicLeadPage::query()->create(['booking_settings' => [...PublicLeadPage::BOOKING_DEFAULTS, 'refund_policy' => 'Refunds within 7 days.']]);
    $invoice = partialInvoice(['tax' => 20000], paid: 50000);

    $this->get(app(InvoicePaymentLinks::class)->url($invoice))
        ->assertOk()
        ->assertSeeInOrder(['Invoice total', 'USD 2,000.00', 'Previously paid', 'USD 500.00', 'Remaining balance', 'USD 1,500.00'])
        ->assertSeeInOrder(['Pay 10%', 'USD 150.00', 'Pay 25%', 'USD 375.00', 'Pay 50%', 'USD 750.00', 'Pay 75%', 'USD 1,125.00', 'Pay full amount'])
        // 25%: 375.00, of which 37.50 is tax, plus 4% charge.
        ->assertSeeInOrder(['Selected payment amount', 'USD 375.00', 'USD 37.50', 'USD 15.00', 'USD 390.00'])
        ->assertSee('Card payments are processed by PayPal.')
        ->assertSee('Bank charges are not refunded.')
        ->assertSee('Refunds within 7 days.');
});

test('checkout charges the chosen share of the balance', function () {
    enableCardPayments(4);
    $invoice = partialInvoice(paid: 50000);
    fakePaypalOrder();

    $this->get(payStartUrl($invoice, 25))->assertRedirect('https://paypal.test/approve');

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/v2/checkout/orders')
        && $request['purchase_units'][0]['amount']['value'] === '390.00');
});

test('a percentage the invoice does not offer is refused', function () {
    enableCardPayments();
    $invoice = partialInvoice();
    Http::fake();

    $this->get(payStartUrl($invoice, 5))
        ->assertSessionHas('payment_error', 'That payment option is not available for this invoice. Please choose another.');

    Http::assertNothingSent();
});

test('draft, cancelled and deleted invoices cannot be paid through a link', function () {
    enableCardPayments();
    Http::fake();
    $draft = partialInvoice(['status' => 'draft']);
    $cancelled = partialInvoice(['status' => 'cancelled']);
    $deleted = partialInvoice();
    $deleted->delete();
    $show = fn (Invoice $invoice): string => URL::temporarySignedRoute('public.pay.show', now()->addDay(), ['invoice' => $invoice->id]);

    $this->get($show($draft))->assertNotFound();
    $this->get($show($deleted))->assertNotFound();
    $this->get($show($cancelled))->assertOk()->assertSee('has been cancelled')->assertDontSee('via PayPal');
    $this->get(payStartUrl($cancelled, 100))->assertSessionHas('payment_error', 'This invoice is not open for payment.');
    $this->get(payStartUrl($draft, 100))->assertSessionHas('payment_error', 'This invoice is not open for payment.');
    Http::assertNothingSent();
});

test('a second checkout is refused while one is being started', function () {
    enableCardPayments();
    $invoice = partialInvoice();
    Http::fake();
    Cache::lock("invoice-checkout:{$invoice->id}", 30)->get();

    $this->get(payStartUrl($invoice, 100))->assertSessionHas('payment_error');

    Http::assertNothingSent();
});

test('a card payment the bank has not answered for holds its amount back', function () {
    enableCardPayments();
    $invoice = partialInvoice();
    $invoice->payments()->create(['amount' => 150000, 'currency' => 'USD', 'method' => 'hbl', 'type' => 'installment', 'status' => 'pending', 'transaction_ref' => 'ORDER1']);
    fakePaypalOrder();

    $this->get(payStartUrl($invoice, 50))->assertSessionHas('payment_error');
    $this->get(payStartUrl($invoice, 25))->assertRedirect('https://paypal.test/approve');
});

test('a promo code on the payment page comes off the invoice total and a gift card pays the balance', function () {
    PromoCode::query()->create(['code' => 'SAVE10', 'discount_type' => 'percent', 'discount_value' => 10, 'is_active' => true]);
    GiftVoucher::query()->create(['code' => 'GV-100', 'value' => 10000, 'currency' => 'USD', 'status' => 'unredeemed']);
    $invoice = partialInvoice(paid: 50000);
    $url = URL::temporarySignedRoute('public.pay.code', now()->addDay(), ['invoice' => $invoice->id]);

    $this->post($url, ['kind' => 'promo', 'code' => 'save10'])->assertSessionHas('payment_success');
    $this->post($url, ['kind' => 'voucher', 'code' => 'gv-100'])->assertSessionHas('payment_success');

    // 10% of the 2,000 total, not of the 1,500 still owed; then 100 of credit.
    expect($invoice->refresh()->total)->toBe(180000)
        ->and($invoice->balanceDue())->toBe(120000);
});

test('the code form cannot use another agency\'s gift card, and needs its signature', function () {
    $other = Tenant::factory()->create(['name' => 'Other Agency', 'slug' => 'other-agency']);
    app(TenantContext::class)->wrap($other, fn () => GiftVoucher::query()->create(['code' => 'GV-THEIRS', 'value' => 10000, 'currency' => 'USD', 'status' => 'unredeemed']));
    $invoice = partialInvoice();

    $this->post(URL::temporarySignedRoute('public.pay.code', now()->addDay(), ['invoice' => $invoice->id]), ['kind' => 'voucher', 'code' => 'GV-THEIRS'])
        ->assertSessionHas('payment_error');
    $this->post("/pay/{$invoice->id}/code", ['kind' => 'voucher', 'code' => 'GV-THEIRS'])->assertForbidden();

    expect($invoice->refresh()->balanceDue())->toBe(200000);
});

test('unsettled invoices past their due date become overdue and stay so while part paid', function () {
    $late = partialInvoice(['due_date' => today()->subDay()]);
    $dueToday = partialInvoice(['due_date' => today()]);

    $this->artisan('app:mark-overdue-invoices')->assertSuccessful();
    $late->refresh()->payments()->create(['amount' => 100, 'currency' => 'USD', 'method' => 'cash', 'type' => 'installment', 'status' => 'completed']);

    expect($late->refresh()->status)->toBe('overdue')
        ->and($dueToday->refresh()->status)->toBe('issued');
});

test('sending a payment link saves the options chosen for it and marks the invoice sent', function () {
    Notification::fake();
    enableCardPayments();
    $owner = invoiceOwner();
    $invoice = partialInvoice();
    expect($invoice->statusLabel())->toBe('Unpaid');

    Livewire::actingAs($owner, 'tenant')->test(ListInvoices::class)
        ->callAction(TestAction::make('sendPaymentLink')->table($invoice));

    expect($invoice->refresh()->statusLabel())->toBe('Sent')
        ->and($invoice->payment_options['percents'])->toBe([10, 25, 50, 75]);
});

test('staff can change the payment options on the invoice form', function () {
    $owner = invoiceOwner();
    $booking = Booking::query()->create(['customer_id' => $this->customer->id, 'trip_name' => 'Everest Base Camp']);
    $invoice = partialInvoice(['booking_id' => $booking->id]);

    Livewire::actingAs($owner, 'tenant')->test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertSee('Payment Options')
        ->set('data.payment_options.percents', ['50', '20'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($invoice->refresh()->payment_options)->toBe(['partial' => true, 'percents' => [20, 50], 'minimum_percent' => 10, 'allow_full' => true]);
});

test('the agency defaults and refund policy are saved in website settings', function () {
    $owner = invoiceOwner();

    Livewire::actingAs($owner, 'tenant')->test(WebsiteSettings::class)
        ->set('data.booking_settings.deposit_percent', 20)
        ->set('data.booking_settings.allow_full_payment', false)
        ->set('data.booking_settings.refund_policy', 'No refunds after departure.')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(PublicLeadPage::query()->sole()->booking_settings)
        ->toMatchArray(['deposit_percent' => 20, 'allow_full_payment' => false, 'partial_payments' => true, 'refund_policy' => 'No refunds after departure.']);
});

test('the portal pay action sends the chosen percentage to checkout', function () {
    enableCardPayments();
    $invoice = partialInvoice();
    Filament::setCurrentPanel('portal');

    Livewire::actingAs($this->customer, 'customer')->test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
        ->callAction('payViaPaypal', ['percent' => 25])
        ->assertRedirect(route('payments.checkout', ['gateway' => 'paypal', 'invoice' => $invoice->id, 'percent' => 25]));

    expect(Payment::query()->count())->toBe(0);
});

test('turning partial payments off keeps the percentages for when they are turned on again', function () {
    $owner = invoiceOwner();
    $booking = Booking::query()->create(['customer_id' => $this->customer->id, 'trip_name' => 'Everest Base Camp']);
    $invoice = partialInvoice(['booking_id' => $booking->id]);

    Livewire::actingAs($owner, 'tenant')->test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
        ->set('data.payment_options.partial', false)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($invoice->refresh()->payment_options)->toBe(['partial' => false, 'percents' => [10, 25, 50, 75], 'minimum_percent' => 10, 'allow_full' => true]);
});
