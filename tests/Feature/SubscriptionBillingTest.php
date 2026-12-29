<?php

use App\Models\Company;
use App\Models\CompanyInvoice;
use App\Models\CompanySubscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-10-15 03:00:00');
});

/**
 * @param  array<string, mixed>  $subscription
 */
function billedTenant(string $slug, int $price, string $cycle, array $subscription, string $tenantStatus = 'active'): CompanySubscription
{
    $tenant = Tenant::factory()->create(['name' => ucfirst($slug), 'slug' => $slug, 'status' => $tenantStatus, 'trial_ends_at' => null]);

    return billedCompany($tenant->company, ['price' => $price, 'billing_cycle' => $cycle], $subscription);
}

/**
 * @param  array<string, mixed>  $plan
 * @param  array<string, mixed>  $subscription
 */
function billedCompany(Company $company, array $plan, array $subscription): CompanySubscription
{
    $plan = SubscriptionPlan::query()->create(['name' => 'Growth', ...$plan]);

    return CompanySubscription::query()->create(['company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now()->subMonth(), ...$subscription]);
}

function invoicesFor(CompanySubscription $subscription): Collection
{
    return CompanyInvoice::query()->with('items')->where('company_subscription_id', $subscription->id)->orderBy('id')->get();
}

test('a due subscription is invoiced for one period and its next billing date moves on a month', function () {
    $subscription = billedTenant('northwind', 4900, 'monthly', ['next_billing_at' => '2026-10-01 00:00:00']);

    $this->artisan('app:bill-subscriptions')->expectsOutput('Created 1 draft invoice(s).')->assertSuccessful();

    $invoice = invoicesFor($subscription)->sole();
    $item = $invoice->items->sole();

    expect($invoice->status)->toBe('draft')
        ->and($invoice->total)->toBe(4900)
        ->and($invoice->due_date->toDateString())->toBe('2026-10-29')
        ->and($item->type)->toBe('subscription')
        ->and($item->period_start->toDateString())->toBe('2026-10-01')
        ->and($item->period_end->toDateString())->toBe('2026-10-31')
        ->and($subscription->fresh()->next_billing_at->toDateString())->toBe('2026-11-01');
});

test('running the billing twice does not invoice the same period twice', function () {
    $subscription = billedTenant('northwind', 4900, 'monthly', ['next_billing_at' => '2026-10-01 00:00:00']);

    $this->artisan('app:bill-subscriptions');
    $this->artisan('app:bill-subscriptions')->expectsOutput('Created 0 draft invoice(s).');

    expect(invoicesFor($subscription))->toHaveCount(1);
});

test('missed periods are caught up with one invoice each', function () {
    $subscription = billedTenant('northwind', 4900, 'monthly', ['next_billing_at' => '2026-08-01 00:00:00']);

    $this->artisan('app:bill-subscriptions');

    expect(invoicesFor($subscription)->map(fn (CompanyInvoice $invoice): string => $invoice->items->sole()->period_start->toDateString())->all())
        ->toBe(['2026-08-01', '2026-09-01', '2026-10-01'])
        ->and($subscription->fresh()->next_billing_at->toDateString())->toBe('2026-11-01');
});

test('a yearly plan advances a year', function () {
    $subscription = billedTenant('northwind', 49000, 'yearly', ['next_billing_at' => '2026-10-10 00:00:00']);

    $this->artisan('app:bill-subscriptions');

    expect($subscription->fresh()->next_billing_at->toDateString())->toBe('2027-10-10')
        ->and(invoicesFor($subscription)->sole()->items->sole()->period_end->toDateString())->toBe('2027-10-09');
});

test('free plans advance without an invoice', function () {
    $subscription = billedTenant('northwind', 0, 'monthly', ['next_billing_at' => '2026-10-01 00:00:00']);

    $this->artisan('app:bill-subscriptions');

    expect(invoicesFor($subscription))->toBeEmpty()
        ->and($subscription->fresh()->next_billing_at->toDateString())->toBe('2026-11-01');
});

test('cancelled subscriptions and suspended tenants are not invoiced', function () {
    $cancelled = billedTenant('cancelled', 4900, 'monthly', ['status' => 'cancelled', 'next_billing_at' => '2026-10-01 00:00:00']);
    $suspended = billedTenant('suspended', 4900, 'monthly', ['next_billing_at' => '2026-10-01 00:00:00'], 'suspended');

    $this->artisan('app:bill-subscriptions')->expectsOutput('Created 0 draft invoice(s).');

    expect(invoicesFor($cancelled))->toBeEmpty()
        ->and(invoicesFor($suspended))->toBeEmpty();
});

test('a subscription without a billing date starts billing at the end of its trial, never retroactively', function () {
    $subscription = billedTenant('northwind', 4900, 'monthly', ['status' => 'trialing', 'next_billing_at' => null]);
    $subscription->company->tenant->update(['trial_ends_at' => '2026-10-20 00:00:00']);
    $withoutTrial = billedTenant('westwind', 4900, 'monthly', ['next_billing_at' => null, 'starts_at' => '2026-01-01 00:00:00']);

    $this->artisan('app:bill-subscriptions');

    expect(invoicesFor($subscription))->toBeEmpty()
        ->and($subscription->fresh()->next_billing_at->toDateString())->toBe('2026-10-20')
        ->and(invoicesFor($withoutTrial))->toHaveCount(1)
        ->and($withoutTrial->fresh()->next_billing_at->toDateString())->toBe('2026-11-15');
});

test('a company without a tenant is billed in its plan currency', function () {
    $company = Company::factory()->create(['name' => 'Lakeside Hotel']);
    $subscription = billedCompany($company, ['type' => 'hosting', 'price' => 500000, 'currency' => 'NPR', 'billing_cycle' => 'yearly'], ['next_billing_at' => '2026-10-15 00:00:00']);

    $this->artisan('app:bill-subscriptions');

    $invoice = invoicesFor($subscription)->sole();
    expect($invoice->status)->toBe('draft')
        ->and($invoice->currency)->toBe('NPR')
        ->and($invoice->total)->toBe(500000)
        ->and($invoice->billed_name)->toBe('Lakeside Hotel')
        ->and($invoice->items->sole()->type)->toBe('hosting');
});

test('a plan billed manually is never invoiced', function () {
    $subscription = billedCompany(Company::factory()->create(), ['type' => 'hosting', 'price' => 500000], ['billing_mode' => 'manual', 'next_billing_at' => '2026-10-01 00:00:00']);

    $this->artisan('app:bill-subscriptions')->expectsOutput('Created 0 draft invoice(s).');

    expect(invoicesFor($subscription))->toBeEmpty()
        ->and($subscription->fresh()->next_billing_at)->toBeNull();
});

test('a suspended tenant pauses only the CRM plan, and a deleted company is not billed', function () {
    $tenant = Tenant::factory()->suspended()->create();
    $due = ['next_billing_at' => '2026-10-01 00:00:00'];
    $crm = billedCompany($tenant->company, ['price' => 4900], $due);
    $hosting = billedCompany($tenant->company, ['type' => 'hosting', 'price' => 1000], $due);
    $deleted = billedCompany(Company::factory()->create(), ['type' => 'hosting', 'price' => 1000], $due);
    $deleted->company->delete();

    $this->artisan('app:bill-subscriptions')->expectsOutput('Created 1 draft invoice(s).');

    expect(invoicesFor($crm))->toBeEmpty()
        ->and(invoicesFor($hosting))->toHaveCount(1)
        ->and(invoicesFor($deleted))->toBeEmpty();
});

test('issuing a draft late dates it today and keeps the days to pay', function () {
    $subscription = billedCompany(Company::factory()->create(), ['price' => 4900], ['next_billing_at' => '2026-10-15 00:00:00']);
    $this->artisan('app:bill-subscriptions');
    $this->travelTo('2026-11-20 09:00:00');

    $invoice = invoicesFor($subscription)->sole();
    $invoice->issue();

    expect($invoice->fresh())
        ->status->toBe('issued')
        ->issue_date->toDateString()->toBe('2026-11-20')
        ->due_date->toDateString()->toBe('2026-12-04');
});

test('issued company invoices past their due date become overdue and stay so after a part payment', function () {
    $company = Company::factory()->create();
    $invoice = CompanyInvoice::query()->create(['company_id' => $company->id, 'status' => 'issued', 'total' => 5000, 'due_date' => '2026-10-14']);
    $draft = CompanyInvoice::query()->create(['company_id' => $company->id, 'status' => 'draft', 'total' => 5000, 'due_date' => '2026-10-14']);

    $this->artisan('app:mark-overdue-invoices')->expectsOutput('Marked 1 invoice(s) overdue.');
    expect($invoice->fresh()->status)->toBe('overdue')->and($draft->fresh()->status)->toBe('draft');

    $invoice->payments()->create(['amount' => 1000, 'currency' => 'USD', 'method' => 'cash', 'status' => 'completed']);
    expect($invoice->fresh()->status)->toBe('overdue');
});
