<?php

use App\Models\Customer;
use App\Models\Lead;
use App\Models\Tenant;
use App\Notifications\CustomerAccountLink;
use App\Services\LeadConversion;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    app(TenantContext::class)->set(Tenant::factory()->create(['name' => 'Himalaya', 'slug' => 'himalaya']));
});

test('converting creates the customer once and reuses it for the next lead with that email', function () {
    $first = Lead::query()->create(['full_name' => 'Asha Gurung', 'email' => 'Asha@Example.com']);
    $second = Lead::query()->create(['full_name' => 'A. Gurung', 'email' => 'asha@example.com']);

    expect(Customer::query()->count())->toBe(0);

    $firstBooking = app(LeadConversion::class)->convert($first);
    $secondBooking = app(LeadConversion::class)->convert($second->fresh());

    $customer = Customer::query()->sole();

    expect($customer->only('full_name', 'email'))->toBe(['full_name' => 'Asha Gurung', 'email' => 'asha@example.com'])
        ->and($firstBooking->customer_id)->toBe($customer->id)
        ->and($secondBooking->customer_id)->toBe($customer->id);
    Notification::assertSentToTimes($customer, CustomerAccountLink::class, 1);
});

test('adding a customer links the earlier leads that share the email', function () {
    $lead = Lead::query()->create(['full_name' => 'Asha', 'email' => 'asha@example.com']);

    $customer = Customer::factory()->create(['email' => 'ASHA@example.com']);

    expect($lead->fresh()->customer_id)->toBe($customer->id);
});

test('a lead without an email cannot be converted', function () {
    $lead = Lead::query()->create(['full_name' => 'Walk In']);

    expect(fn () => app(LeadConversion::class)->convert($lead))->toThrow(LogicException::class)
        ->and(Customer::query()->count())->toBe(0)
        ->and($lead->fresh()->status)->not->toBe('won');
});
