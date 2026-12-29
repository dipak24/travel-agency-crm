<?php

use App\Filament\Tenant\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Tenant\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\GiftVoucher;
use App\Models\Invoice;
use App\Models\PromoCode;
use App\Models\Tenant;
use App\Models\TenantPaymentGateway;
use App\Models\TenantUser;
use App\Services\InvoiceGiftVoucherRedemption;
use App\Services\InvoicePaymentLinks;
use App\Services\InvoicePromoRedemption;
use App\Services\PaymentGateways\PayPalGateway;
use App\Support\TenantContext;
use Database\Seeders\PermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->tenant = Tenant::factory()->create(['name' => 'Northwind Travel', 'slug' => 'northwind-travel', 'currency' => 'USD']);
    app(TenantContext::class)->set($this->tenant);
    $this->customer = Customer::factory()->create();

    foreach (['SAVE10', 'SAVE20'] as $code) {
        PromoCode::query()->create(['code' => $code, 'discount_type' => 'percent', 'discount_value' => (int) substr($code, 4), 'is_active' => true]);
    }

    foreach (['GV-ONE', 'GV-TWO'] as $code) {
        GiftVoucher::query()->create(['code' => $code, 'value' => 5000, 'currency' => 'USD', 'status' => 'unredeemed']);
    }
});

function integrityInvoice(array $overrides = []): Invoice
{
    return Invoice::query()->create([
        'customer_id' => test()->customer->id, 'amount' => 100000, 'total' => 100000, 'currency' => 'USD', 'status' => 'issued', ...$overrides,
    ]);
}

test('only one promo code and one gift card are accepted across a booking and its invoices', function () {
    $booking = Booking::query()->create(['customer_id' => $this->customer->id, 'trip_name' => 'Everest Base Camp']);
    $first = integrityInvoice(['booking_id' => $booking->id]);
    $second = integrityInvoice(['booking_id' => $booking->id]);
    app(InvoicePromoRedemption::class)->apply($first, 'SAVE10');
    app(InvoiceGiftVoucherRedemption::class)->redeem($first, 'GV-ONE');

    expect(fn () => app(InvoicePromoRedemption::class)->apply($second, 'SAVE20'))->toThrow(LogicException::class, 'Only one can be used')
        ->and(fn () => app(InvoiceGiftVoucherRedemption::class)->redeem($second, 'GV-TWO'))->toThrow(LogicException::class, 'Only one can be used');

    $this->get(app(InvoicePaymentLinks::class)->url($second))->assertOk()
        ->assertDontSee('Gift card code')->assertDontSee('name="kind"', false);
});

test('a promo code taken at booking time cannot be followed by another on the invoice', function () {
    $booking = Booking::query()->create(['customer_id' => $this->customer->id, 'trip_name' => 'Everest Base Camp', 'promo_code' => 'SAVE10']);
    $invoice = integrityInvoice(['booking_id' => $booking->id]);

    $this->get(app(InvoicePaymentLinks::class)->url($invoice))->assertOk()
        ->assertDontSee('placeholder="Promo code"', false)->assertSee('Gift card code');
    expect(fn () => app(InvoicePromoRedemption::class)->apply($invoice, 'SAVE20'))->toThrow(LogicException::class);
});

test('a discount that takes the whole total settles the invoice', function () {
    PromoCode::query()->create(['code' => 'FREE', 'discount_type' => 'percent', 'discount_value' => 100, 'is_active' => true]);
    $invoice = integrityInvoice();

    app(InvoicePromoRedemption::class)->apply($invoice, 'FREE');

    expect($invoice->refresh()->status)->toBe('paid')->and($invoice->isPayable())->toBeFalse();
});

test('money already refunded cannot be refunded again', function () {
    $invoice = integrityInvoice();
    $payment = $invoice->payments()->create(['amount' => 5000, 'currency' => 'USD', 'method' => 'paypal', 'type' => 'installment', 'status' => 'completed', 'transaction_ref' => 'CAP1']);
    expect($payment->canBeRefunded())->toBeTrue();

    $invoice->payments()->create(['amount' => 5000, 'currency' => 'USD', 'method' => 'paypal', 'type' => 'refund', 'status' => 'completed', 'transaction_ref' => 'REF1']);

    expect($payment->canBeRefunded())->toBeFalse();
});

test('a paypal payment that was cancelled or is still on hold records nothing', function () {
    TenantPaymentGateway::query()->create(['gateway' => 'paypal', 'enabled' => true, 'credentials' => ['client_id' => 'id', 'client_secret' => 'secret']]);
    $invoice = integrityInvoice();
    Http::fake([
        '*/v1/oauth2/token' => Http::response(['access_token' => 'token']),
        '*/v2/checkout/orders/ORDER1' => Http::response(['status' => 'APPROVED', 'purchase_units' => [['amount' => ['value' => '100.00']]]]),
        '*/v2/checkout/orders/ORDER1/capture' => Http::response(['status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [['id' => 'CAP1', 'status' => 'PENDING', 'amount' => ['value' => '100.00', 'currency_code' => 'USD']]]]]]]),
    ]);
    $return = fn (array $query) => app(PayPalGateway::class)->handleReturn(Request::create('/return', 'GET', $query), $invoice);

    expect($return(['token' => 'ORDER1', 'paypal_cancel' => '1'])->status)->toBe('cancelled')
        ->and($return(['token' => 'ORDER1'])->status)->toBe('pending')
        ->and($invoice->payments()->count())->toBe(0);
});

test('staff redeem a gift card by code and the invoice form works out the total', function () {
    (new PermissionSeeder)->run();
    app(TenantContext::class)->set($this->tenant);
    $owner = TenantUser::factory()->create(['tenant_id' => $this->tenant->id]);
    $owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $this->tenant->id)->first()
        ?? Role::query()->create(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $this->tenant->id]));
    Filament::setCurrentPanel('tenant');
    $booking = Booking::query()->create(['customer_id' => $this->customer->id, 'trip_name' => 'Everest Base Camp']);
    $invoice = integrityInvoice(['booking_id' => $booking->id]);

    Livewire::actingAs($owner, 'tenant')->test(ListInvoices::class)
        ->callAction(TestAction::make('redeemGiftCard')->table($invoice), ['code' => 'GV-ONE'])
        ->assertActionHidden(TestAction::make('redeemGiftCard')->table($invoice));

    expect(GiftVoucher::query()->where('code', 'GV-ONE')->value('value'))->toBe(0)
        ->and($invoice->refresh()->balanceDue())->toBe(95000);

    Livewire::actingAs($owner, 'tenant')->test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
        ->set('data.amount', '1200')
        ->set('data.tax', '100')
        ->set('data.discount', '50')
        ->assertSet('data.total', '1250.00');
});
