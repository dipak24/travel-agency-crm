<?php

use App\Filament\Tenant\Resources\BookingResource\Pages\EditBooking;
use App\Http\Controllers\Payments\PublicPaymentController;
use App\Models\Booking;
use App\Models\BookingMessage;
use App\Models\Customer;
use App\Models\FixedDeparture;
use App\Models\Invoice;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantPaymentGateway;
use App\Models\TenantUser;
use App\Services\BookingAddonRequest;
use App\Services\BookingConversation;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->tenant = Tenant::factory()->create(['name' => 'Himalayan Trails', 'slug' => 'himalayan-trails']);
    app(TenantContext::class)->set($this->tenant);
    $this->customer = Customer::factory()->create();
});

function securityInvoice(Customer $customer): Invoice
{
    return Invoice::query()->create(['customer_id' => $customer->id, 'amount' => 50000, 'total' => 50000, 'currency' => 'USD', 'status' => 'issued']);
}

function enablePaypal(): void
{
    TenantPaymentGateway::query()->create([
        'gateway' => 'paypal',
        'enabled' => true,
        'credentials' => ['mode' => 'sandbox', 'client_id' => 'id', 'client_secret' => 'secret'],
    ]);
}

function securityOwner(Tenant $tenant): TenantUser
{
    test()->seed();
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create(['tenant_id' => $tenant->id]);
    $owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $tenant->id)->firstOrFail());

    return $owner;
}

it('gives no signed invoice link to someone who only guesses the invoice number', function (array $query) {
    $invoice = securityInvoice($this->customer);
    TenantPaymentGateway::query()->create(['gateway' => 'pay_later', 'enabled' => true]);

    $this->get(route('public.pay.return', ['gateway' => 'pay_later', 'invoice' => $invoice->id, ...$query]))
        ->assertForbidden();
})->with([
    'no key' => [[]],
    'wrong key' => [['key' => 'abc']],
    'key as array' => [['key' => ['a']]],
]);

it('sends the holder of the return key back to the signed invoice page', function () {
    $invoice = securityInvoice($this->customer);

    $response = $this->get(route('public.pay.return', ['gateway' => 'pay_later', 'invoice' => $invoice->id, 'key' => PublicPaymentController::returnKey($invoice->id)]));

    expect($response->headers->get('Location'))->toContain("/pay/{$invoice->id}?", 'signature=');
});

it('answers an unknown payment gateway with not found', function () {
    $invoice = securityInvoice($this->customer);

    $this->get(route('public.pay.return', ['gateway' => 'nope', 'invoice' => $invoice->id, 'key' => PublicPaymentController::returnKey($invoice->id)]))
        ->assertNotFound();
});

it('never puts a malformed PayPal order token into an API call', function () {
    $invoice = securityInvoice($this->customer);
    enablePaypal();
    Http::fake();

    $this->get(route('public.pay.return', ['gateway' => 'paypal', 'invoice' => $invoice->id, 'key' => PublicPaymentController::returnKey($invoice->id), 'token' => '../../payments/captures/X']))
        ->assertSessionHas('payment_error');

    Http::assertNothingSent();
});

it('credits a PayPal capture to the invoice the order was raised for', function () {
    $invoice = securityInvoice($this->customer);
    $other = securityInvoice($this->customer);
    enablePaypal();
    Http::fake([
        '*/v1/oauth2/token' => Http::response(['access_token' => 'token']),
        '*/v2/checkout/orders/ORDER9' => Http::response(['status' => 'APPROVED', 'purchase_units' => [['custom_id' => "{$other->id}:0", 'amount' => ['value' => '500.00']]]]),
        '*/v2/checkout/orders/ORDER9/capture' => Http::response(['status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [
            ['id' => 'CAP9', 'amount' => ['value' => '500.00', 'currency_code' => 'USD'], 'custom_id' => "{$other->id}:0"],
        ]]]]]),
    ]);

    $this->get(route('public.pay.return', ['gateway' => 'paypal', 'invoice' => $invoice->id, 'key' => PublicPaymentController::returnKey($invoice->id), 'token' => 'ORDER9']));

    expect(Payment::query()->sole()->invoice_id)->toBe($other->id);
});

it('shows a plain message, not the gateway error, when PayPal refuses a capture', function () {
    $invoice = securityInvoice($this->customer);
    enablePaypal();
    Http::fake([
        '*/v1/oauth2/token' => Http::response(['access_token' => 'token']),
        '*' => Http::response(['debug_id' => 'SECRET-DEBUG'], 422),
    ]);

    $this->get(route('public.pay.return', ['gateway' => 'paypal', 'invoice' => $invoice->id, 'key' => PublicPaymentController::returnKey($invoice->id), 'token' => 'ORDER9']))
        ->assertSessionHas('payment_error', 'PayPal could not confirm this payment. Check the invoice before trying again.');
});

it('does not let a forged forwarded header change the host or the visitor address', function () {
    Route::get('/_probe', fn () => [request()->getHost(), request()->ip()]);
    $headers = ['X-Forwarded-For' => '1.2.3.4', 'X-Forwarded-Host' => 'evil.example'];

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get('/_probe', $headers)
        ->assertExactJson(['localhost', '203.0.113.9']);

    // A proxy on a private network is believed about the visitor's address, never the host.
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.1'])->get('/_probe', $headers)
        ->assertExactJson(['localhost', '1.2.3.4']);
});

it('never reuses an invoice number, even after one is deleted for good', function () {
    $first = securityInvoice($this->customer);
    $second = securityInvoice($this->customer);
    $first->forceDelete();

    $third = securityInvoice($this->customer);

    expect($third->invoice_no)->not->toBe($second->invoice_no)
        ->and($third->invoice_no)->toEndWith('-0003');
});

it('skips an invoice number that was already typed in by hand', function () {
    $year = now()->year;
    Invoice::query()->create(['customer_id' => $this->customer->id, 'invoice_no' => "HIMALAYANTRAILS-{$year}-0001", 'total' => 1, 'status' => 'draft']);

    expect(securityInvoice($this->customer)->invoice_no)->toBe("HIMALAYANTRAILS-{$year}-0002");
});

it('cancels the booking and frees its seats when a cancellation request is approved, and stays cancelled on save', function () {
    $owner = securityOwner($this->tenant);
    $departure = FixedDeparture::factory()->create(['package_id' => Package::factory()->create()->id, 'total_slots' => 10, 'booked_slots' => 2]);
    $booking = Booking::factory()->create(['customer_id' => $this->customer->id, 'booking_type' => 'fixed_group', 'fixed_departure_id' => $departure->id, 'package_id' => $departure->package_id, 'pax_count' => 2, 'status' => 'confirmed']);
    $request = app(BookingConversation::class)->fromCustomer($booking, $this->customer, 'Please cancel.', 'cancellation');
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test(EditBooking::class, ['record' => $booking->getRouteKey()])
        ->callAction('requestStatus', data: ['status' => 'approved'], arguments: ['message' => $request->id])
        ->assertSet('data.status', 'cancelled')
        ->call('save')
        ->assertHasNoFormErrors()
        ->callAction('requestStatus', data: ['status' => 'rejected'], arguments: ['message' => $request->id]);

    expect($booking->refresh()->status)->toBe('cancelled')
        ->and($departure->refresh()->booked_slots)->toBe(0)
        ->and(BookingMessage::query()->find($request->id)->status)->toBe('approved');
});

it('keeps an add-on approved from the conversation when the open form is saved', function () {
    $owner = securityOwner($this->tenant);
    $booking = Booking::factory()->create(['customer_id' => $this->customer->id, 'per_person_price' => 100000, 'pax_count' => 1, 'start_date' => now()->addMonth(), 'end_date' => now()->addMonth()->addDays(4)]);
    $addon = app(BookingAddonRequest::class)->request($booking, Service::factory()->create(['price' => 5000]), 1, $this->customer->email);
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test(EditBooking::class, ['record' => $booking->getRouteKey()])
        ->callAction('requestStatus', data: ['status' => 'approved'], arguments: ['message' => BookingMessage::query()->sole()->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($addon->refresh()->status)->toBe('approved')
        ->and($booking->refresh()->total_amount)->toBe(105000);
});
