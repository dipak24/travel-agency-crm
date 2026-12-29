<?php

use App\Filament\Tenant\Resources\BookingResource\Pages\CreateBooking;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\FixedDeparture;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Notifications\BookingCreated;
use App\Notifications\BookingReceived;
use App\Notifications\InquiryReceived;
use App\Notifications\PaymentReceived;
use App\Services\AgencyAlert;
use App\Services\LeadConversion;
use App\Services\PublicBooking;
use App\Services\PublicInquiry;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->tenant = Tenant::factory()->create([
        'slug' => 'himalayan-trails', 'currency' => 'NPR',
        'contact_email' => 'hello@trails.test', 'notification_email' => 'bookings@trails.test',
    ]);
    app(TenantContext::class)->set($this->tenant);
});

function expectBookingAlertTo(string $email): void
{
    Notification::assertSentOnDemandTimes(BookingCreated::class, 1);
    Notification::assertSentOnDemand(BookingCreated::class, fn (BookingCreated $alert, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === $email);
}

test('a website booking alerts the notification email with the final price and a link to it', function () {
    $package = Package::factory()->create(['name' => 'Everest Base Camp', 'sales_price' => 100000]);

    app(PublicBooking::class)->book($package, null, [
        'full_name' => 'Asha Gurung', 'email' => 'asha@example.test', 'pax_count' => 2, 'start_date' => now()->addMonth()->toDateString(),
    ]);

    expectBookingAlertTo('bookings@trails.test');
    $booking = Booking::query()->sole();

    Notification::assertSentOnDemand(BookingCreated::class, function (BookingCreated $alert, array $channels, AnonymousNotifiable $to) use ($booking): bool {
        $html = (string) $alert->toMail($to)->render();

        expect($html)->toContain('Asha Gurung', 'NPR 2,000.00', 'Customer, on the website', 'http://himalayan-trails.localhost', "/tenant/bookings/{$booking->id}/edit");

        return true;
    });
});

test('only the customer who booked is emailed a confirmation, not the other travellers', function () {
    $package = Package::factory()->create(['name' => 'Everest Base Camp', 'sales_price' => 100000]);

    app(PublicBooking::class)->book($package, null, [
        'full_name' => 'Asha Gurung', 'email' => 'asha@example.test', 'pax_count' => 3, 'start_date' => now()->addMonth()->toDateString(),
    ]);

    $customer = Customer::query()->sole();
    Notification::assertSentTimes(BookingReceived::class, 1);
    Notification::assertSentTo($customer, BookingReceived::class, function (BookingReceived $confirmation) use ($customer): bool {
        expect((string) $confirmation->toMail($customer)->render())
            ->toContain('Hello Asha Gurung', 'Travellers: 3', 'NPR 3,000.00', 'http://himalayan-trails.localhost', 'signature=');

        return true;
    });
});

test('an online payment alerts the notification email once, naming what was paid for', function (array $invoice, string $paidFor) {
    $payment = Payment::query()->create([
        'invoice_id' => Invoice::query()->create(['customer_id' => Customer::factory()->create(['full_name' => 'Asha Gurung'])->id, 'amount' => 50000, 'total' => 50000, 'currency' => 'NPR', 'status' => 'issued', ...$invoice])->id,
        'amount' => 20000, 'currency' => 'NPR', 'method' => 'paypal', 'type' => 'installment', 'status' => 'completed', 'transaction_ref' => 'CAPTURE1',
    ]);

    app(AgencyAlert::class)->payment($payment);
    app(AgencyAlert::class)->payment($payment);

    Notification::assertSentOnDemandTimes(PaymentReceived::class, 1);
    Notification::assertSentOnDemand(PaymentReceived::class, function (PaymentReceived $alert, array $channels, AnonymousNotifiable $to) use ($paidFor): bool {
        expect($to->routes['mail'])->toBe('bookings@trails.test')
            ->and((string) $alert->toMail($to)->render())->toContain('Asha Gurung', 'NPR 200.00', 'NPR 300.00', 'PayPal', $paidFor);

        return true;
    });
})->with([
    'an invoice' => [[], 'For: Invoice '],
    'gift vouchers' => [['purpose' => 'gift_voucher_purchase'], 'For: Gift voucher purchase'],
]);

test('a booking added in the staff form alerts the notification email', function () {
    $this->seed();
    app(TenantContext::class)->set($this->tenant);
    $staff = TenantUser::factory()->create(['name' => 'Pema Sherpa']);
    $staff->assignRole(Role::query()->where('name', 'Tenant Owner')->where('team_id', $this->tenant->id)->firstOrFail());
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($staff, 'tenant')->test(CreateBooking::class)
        ->set('data.customer_id', Customer::factory()->create()->id)
        ->set('data.package_id', Package::factory()->create()->id)
        ->set('data.trip_name', 'Langtang Trek')
        ->set('data.duration_days', 3)
        ->set('data.start_date', now()->addMonth()->toDateString())
        ->call('create')
        ->assertHasNoErrors();

    expectBookingAlertTo('bookings@trails.test');
});

test('a converted lead alerts the notification email', function () {
    $staff = TenantUser::factory()->create();
    $lead = Lead::query()->create(['customer_id' => Customer::factory()->create()->id, 'status' => 'new', 'pax_count' => 2]);

    app(LeadConversion::class)->convert($lead, staff: $staff);

    expectBookingAlertTo('bookings@trails.test');
});

test('the alert falls back to the contact email, then the owner login', function (?string $contactEmail, string $expected) {
    TenantUser::factory()->create(['email' => 'owner@trails.test', 'status' => 'active']);
    TenantUser::factory()->create(['email' => 'agent@trails.test', 'status' => 'active']);
    $this->tenant->update(['notification_email' => null, 'contact_email' => $contactEmail]);

    app(AgencyAlert::class)->booking(Booking::factory()->create());

    expectBookingAlertTo($expected);
})->with([
    'contact email' => ['hello@trails.test', 'hello@trails.test'],
    'owner login' => [null, 'owner@trails.test'],
]);

test('website inquiries and waitlist sign-ups alert the notification email', function () {
    $departure = FixedDeparture::factory()->create(['package_id' => Package::factory()->create(['status' => 'published'])->id, 'status' => 'full', 'start_date' => now()->addMonth(), 'end_date' => now()->addMonths(2), 'total_slots' => 1, 'booked_slots' => 1]);
    $visitor = ['full_name' => 'Asha Gurung', 'email' => 'asha@example.test'];

    app(PublicInquiry::class)->submitInquiry([...$visitor, 'destination' => 'Mustang']);
    app(PublicInquiry::class)->joinWaitlist($departure->id, $visitor);

    Notification::assertSentOnDemandTimes(InquiryReceived::class, 2);
    Notification::assertSentOnDemand(InquiryReceived::class, fn (InquiryReceived $alert, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'bookings@trails.test'
        && str_contains((string) $alert->toMail($to)->render(), "/tenant/leads/{$alert->lead->id}/edit"));
});

test('a booking that is rolled back alerts nobody', function () {
    try {
        DB::transaction(function (): void {
            app(AgencyAlert::class)->booking(Booking::factory()->create());

            throw new RuntimeException('No seats left');
        });
    } catch (RuntimeException) {
    }

    Notification::assertNothingSent();
});
