<?php

use App\Filament\Resources\CompanyInvoiceResource\Pages\CreateCompanyInvoice;
use App\Filament\Resources\CompanyInvoiceResource\Pages\EditCompanyInvoice;
use App\Filament\Resources\CompanyInvoiceResource\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\CompanyPaymentResource\Pages\CreateCompanyPayment;
use App\Filament\Resources\CompanyPaymentResource\Pages\EditCompanyPayment;
use App\Filament\Resources\CompanyResource\Pages\CreateCompany;
use App\Filament\Resources\CompanyResource\Pages\EditCompany;
use App\Filament\Resources\CompanyResource\Pages\ListCompanies;
use App\Filament\Resources\CompanyResource\RelationManagers\InvoicesRelationManager;
use App\Filament\Resources\CompanyResource\RelationManagers\SubscriptionsRelationManager;
use App\Filament\Resources\SubscriptionPlanResource\Pages\CreateSubscriptionPlan;
use App\Models\Company;
use App\Models\CompanyInvoice;
use App\Models\CompanyPayment;
use App\Models\CompanySubscription;
use App\Models\SubscriptionPlan;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use Filament\Actions\CreateAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed();
    $this->admin = SuperAdmin::query()->where('email', 'admin@example.com')->firstOrFail();
    $this->company = Company::factory()->create(['name' => 'Lakeside Hotel', 'currency' => 'NPR']);
});

/**
 * fillForm() doesn't persist state on this project's exact Filament/Livewire
 * combination — see .ai/rules/feature.md. Route around it with direct set().
 */
function fillBillingForm(Testable $test, array $data): Testable
{
    foreach ($data as $key => $value) {
        $test->set("data.{$key}", $value);
    }

    return $test;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function companyInvoice(Company $company, array $attributes = []): CompanyInvoice
{
    return CompanyInvoice::query()->create(['company_id' => $company->id, 'status' => 'issued', 'currency' => 'NPR', 'total' => 5000, ...$attributes]);
}

test('a platform admin can open every billing page, and one without the permission cannot', function () {
    $invoice = companyInvoice($this->company);
    $payment = $invoice->payments()->create(['amount' => 100, 'currency' => 'NPR', 'method' => 'cash', 'status' => 'completed']);

    foreach (['companies', "companies/{$this->company->id}/edit", 'companies/create', 'subscription-plans', 'subscription-plans/create',
        'company-invoices', 'company-invoices/create', "company-invoices/{$invoice->id}/edit",
        'company-payments', 'company-payments/create', "company-payments/{$payment->id}/edit"] as $page) {
        $this->actingAs($this->admin, 'super_admin')->get("/admin/{$page}")->assertOk();
    }

    $unprivileged = SuperAdmin::factory()->create();

    foreach ([Company::class, CompanySubscription::class, CompanyInvoice::class, CompanyPayment::class, SubscriptionPlan::class] as $model) {
        expect(Gate::forUser($unprivileged)->allows('viewAny', $model))->toBeFalse();
    }
});

test('a platform admin can create a subscription plan with its own type and currency', function () {
    $test = Livewire::actingAs($this->admin, 'super_admin')->test(CreateSubscriptionPlan::class);

    fillBillingForm($test, ['name' => 'Basic Hosting', 'type' => 'hosting', 'currency' => 'NPR', 'price' => 99, 'billing_cycle' => 'yearly'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(SubscriptionPlan::query()->where('name', 'Basic Hosting')->sole())
        ->type->toBe('hosting')
        ->currency->toBe('NPR')
        ->price->toBe(9900)
        ->features->toBeNull();
});

test('a platform admin can create a company, and a PAN number is used only once', function () {
    $create = fn (): Testable => fillBillingForm(Livewire::actingAs($this->admin, 'super_admin')->test(CreateCompany::class), [
        'name' => 'Pokhara Cafe', 'pan_number' => '601234567', 'email' => 'hello@cafe.test', 'address' => 'Lakeside',
        'phone_dial_code' => '+977', 'phone_number' => '9800000001', 'currency' => 'NPR',
    ])->call('create');

    $create()->assertHasNoFormErrors();
    $create()->assertHasFormErrors(['pan_number' => 'unique', 'email' => 'unique']);

    expect(Company::query()->where('pan_number', '601234567')->sole()->tenant)->toBeNull();
});

test('a company with a tenant cannot be deleted from the list, a billing-only one can', function () {
    $tenant = Tenant::factory()->create();

    Livewire::actingAs($this->admin, 'super_admin')->test(ListCompanies::class)
        ->assertActionHidden(TestAction::make('delete')->table($tenant->company))
        ->callAction(TestAction::make('delete')->table($this->company));

    expect($this->company->fresh()->trashed())->toBeTrue();
});

test('a company page shows its plans and invoices', function () {
    $invoice = companyInvoice($this->company);
    $plan = SubscriptionPlan::query()->create(['name' => 'Hosting', 'type' => 'hosting', 'price' => 100]);
    $subscription = $this->company->subscriptions()->create(['plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now()]);
    $page = ['ownerRecord' => $this->company, 'pageClass' => EditCompany::class];
    $this->actingAs($this->admin, 'super_admin');

    Livewire::test(SubscriptionsRelationManager::class, $page)->assertOk()->assertCanSeeTableRecords([$subscription]);
    Livewire::test(InvoicesRelationManager::class, $page)->assertOk()->assertCanSeeTableRecords([$invoice]);
});

test('a company without a tenant is invoiced with line items and its own copy of the details', function () {
    $test = Livewire::actingAs($this->admin, 'super_admin')->test(CreateCompanyInvoice::class)->set('data.company_id', $this->company->id);

    expect($test->get('data'))
        ->billed_name->toBe('Lakeside Hotel')
        ->billed_pan_number->toBe($this->company->pan_number)
        ->billed_phone_number->toBe($this->company->phone_number)
        ->currency->toBe('NPR');

    fillBillingForm($test, [
        'tax' => 13,
        'items' => [
            ['type' => 'hosting', 'description' => 'Hosting', 'qty' => 2, 'unit_price' => 49, 'period_start' => '2026-01-01', 'period_end' => '2026-12-31'],
            ['type' => 'domain', 'description' => 'Domain renewal', 'qty' => 1, 'unit_price' => 15],
        ],
    ])->call('create')->assertHasNoFormErrors();

    $invoice = $this->company->invoices()->sole();
    expect($invoice->subtotal)->toBe(11300)
        ->and($invoice->total)->toBe(12600)
        ->and($invoice->issued_by)->toBe($this->admin->id)
        ->and($invoice->invoice_no)->toBe('PB-'.now()->year.'-0001')
        ->and(companyInvoice(Company::factory()->create())->invoice_no)->toBe('PB-'.now()->year.'-0002');

    // Saving again keeps the lines, including the period they cover.
    Livewire::actingAs($this->admin, 'super_admin')->test(EditCompanyInvoice::class, ['record' => $invoice->id])
        ->set('data.notes', 'Thank you')->call('save')->assertHasNoFormErrors();

    expect($invoice->fresh())->total->toBe(12600)->notes->toBe('Thank you')
        ->and($invoice->items()->oldest('id')->first()->period_end->toDateString())->toBe('2026-12-31');
});

test('the invoice and transaction forms opened from a company start with it', function () {
    $this->actingAs($this->admin, 'super_admin');

    expect(Livewire::withQueryParams(['company_id' => $this->company->id])->test(CreateCompanyInvoice::class)->get('data'))
        ->company_id->toEqual($this->company->id)
        ->billed_name->toBe('Lakeside Hotel')
        ->and(Livewire::withQueryParams(['company_id' => $this->company->id])->test(CreateCompanyPayment::class)->get('data'))
        ->company_id->toEqual($this->company->id)
        ->currency->toBe('NPR');
});

test('editing a company never changes an invoice, and an issued one keeps its customer', function () {
    $invoice = companyInvoice($this->company);
    $pan = $this->company->pan_number;

    $this->company->update(['name' => 'Renamed Hotel', 'pan_number' => '999999999', 'address' => 'Elsewhere']);

    expect($invoice->fresh())->billed_name->toBe('Lakeside Hotel')->billed_pan_number->toBe($pan);

    Livewire::actingAs($this->admin, 'super_admin')->test(EditCompanyInvoice::class, ['record' => $invoice->id])
        ->set('data.company_id', Company::factory()->create()->id)
        ->set('data.billed_name', 'Someone Else')
        ->call('save');

    expect($invoice->fresh())->billed_name->toBe('Lakeside Hotel')->company_id->toBe($this->company->id);
});

test('a platform admin opens an invoice PDF inline, billed to the details on the invoice', function () {
    $invoice = companyInvoice($this->company);
    $this->company->update(['name' => 'Renamed Hotel']);
    $billedTo = null;
    view()->composer('pdf.invoice', function ($view) use (&$billedTo): void {
        $billedTo = $view->getData()['billedTo'];
    });

    $response = $this->actingAs($this->admin, 'super_admin')->get("/admin/company-invoices/{$invoice->id}/pdf");

    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($response->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($billedTo['name'])->toBe('Lakeside Hotel')
        ->and($billedTo['lines'])->toContain("PAN: {$this->company->pan_number}");
});

test('partial, full and refunded payments move an invoice through its statuses', function () {
    $invoice = companyInvoice($this->company);
    $pay = fn (int $amount, string $type = 'installment') => $invoice->payments()->create(['amount' => $amount, 'currency' => 'NPR', 'method' => 'bank_transfer', 'type' => $type, 'status' => 'completed', 'paid_at' => now()]);

    $pay(2000);
    expect($invoice->fresh())->status->toBe('partially_paid')->balanceDue()->toBe(3000);

    $pay(3000, 'final');
    expect($invoice->fresh())->status->toBe('paid')->balanceDue()->toBe(0);

    $pay(1000, 'refund');
    expect($invoice->fresh())->status->toBe('partially_paid')->balanceDue()->toBe(1000);
});

test('an advance is recorded without an invoice and can be linked to one later', function () {
    $invoice = companyInvoice($this->company);

    fillBillingForm(Livewire::actingAs($this->admin, 'super_admin')->test(CreateCompanyPayment::class), [
        'company_id' => $this->company->id, 'amount' => 20, 'method' => 'cash', 'type' => 'advance',
    ])->call('create')->assertHasNoFormErrors();

    $payment = $this->company->payments()->sole();
    expect($payment)->amount->toBe(2000)->currency->toBe('NPR')->company_invoice_id->toBeNull()->recorded_by->toBe($this->admin->id)
        ->and($this->company->unallocatedByCurrency())->toBe(['NPR' => 2000])
        ->and($invoice->fresh()->status)->toBe('issued');

    Livewire::actingAs($this->admin, 'super_admin')->test(EditCompanyPayment::class, ['record' => $payment->id])
        ->set('data.company_invoice_id', $invoice->id)
        ->call('save')->assertHasNoFormErrors();

    expect($payment->fresh()->amount)->toBe(2000)
        ->and($invoice->fresh()->status)->toBe('partially_paid')
        ->and($this->company->unallocatedByCurrency())->toBe([])
        ->and($this->company->outstandingByCurrency())->toBe(['NPR' => 3000]);
});

test('moving a payment to another invoice updates both', function () {
    [$first, $second] = [companyInvoice($this->company), companyInvoice($this->company)];
    $payment = $first->payments()->create(['amount' => 5000, 'currency' => 'NPR', 'method' => 'cash', 'status' => 'completed']);
    expect($first->fresh()->status)->toBe('paid');

    $payment->update(['company_invoice_id' => $second->id]);

    expect($first->fresh()->status)->toBe('issued')->and($second->fresh()->status)->toBe('paid');
});

test('a transaction must match its invoice currency, its company and a new reference', function () {
    $invoice = companyInvoice($this->company);
    $foreign = companyInvoice(Company::factory()->create());
    $invoice->payments()->create(['amount' => 100, 'currency' => 'NPR', 'method' => 'cash', 'status' => 'completed', 'transaction_ref' => 'TXN-1']);
    $form = fn (array $data): Testable => fillBillingForm(Livewire::actingAs($this->admin, 'super_admin')->test(CreateCompanyPayment::class), [
        'company_id' => $this->company->id, 'company_invoice_id' => $invoice->id, 'method' => 'cash', ...$data,
    ]);

    // The balance and currency are filled in from the invoice.
    expect($form([])->get('data'))->amount->toEqual(49)->currency->toBe('NPR');

    $form(['currency' => 'USD'])->call('create')->assertHasFormErrors(['currency']);
    $form(['transaction_ref' => 'TXN-1'])->call('create')->assertHasFormErrors(['transaction_ref']);
    $form(['company_invoice_id' => $foreign->id, 'amount' => 1])->call('create')->assertHasFormErrors(['company_invoice_id']);
    expect(CompanyPayment::query()->count())->toBe(1);
});

test('the payments tab of an invoice starts from its balance and is closed on a draft', function () {
    $invoice = companyInvoice($this->company);
    $payments = fn (CompanyInvoice $invoice): Testable => Livewire::actingAs($this->admin, 'super_admin')
        ->test(PaymentsRelationManager::class, ['ownerRecord' => $invoice, 'pageClass' => EditCompanyInvoice::class]);

    $payments($invoice)
        ->mountAction(TestAction::make(CreateAction::class)->table())
        ->assertSchemaStateSet(['amount' => 50, 'currency' => 'NPR']);

    $payments(companyInvoice($this->company, ['status' => 'draft']))->assertActionHidden(TestAction::make(CreateAction::class)->table());
});

test('only the CRM plan of a company controls its tenant features', function () {
    $tenant = Tenant::factory()->create();
    $crm = SubscriptionPlan::query()->create(['name' => 'Growth']);
    $hosting = SubscriptionPlan::query()->create(['name' => 'Hosting', 'type' => 'hosting']);

    foreach ([$crm, $hosting] as $plan) {
        $tenant->company->subscriptions()->create(['plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now()]);
    }

    expect($tenant->activeSubscription->plan_id)->toBe($crm->id)
        ->and(Tenant::query()->with('activeSubscription.plan')->find($tenant->id)->activeSubscription->plan_id)->toBe($crm->id)
        ->and($tenant->company->currentCrmSubscription()->plan_id)->toBe($crm->id);
});

test('a company can hold several plans but only one current CRM plan', function () {
    $crm = SubscriptionPlan::query()->create(['name' => 'Growth']);
    $otherCrm = SubscriptionPlan::query()->create(['name' => 'Scale']);
    $hosting = SubscriptionPlan::query()->create(['name' => 'Hosting', 'type' => 'hosting']);
    $add = fn (SubscriptionPlan $plan): Testable => Livewire::actingAs($this->admin, 'super_admin')
        ->test(SubscriptionsRelationManager::class, ['ownerRecord' => $this->company, 'pageClass' => EditCompany::class])
        ->callAction(TestAction::make(CreateAction::class)->table(), ['plan_id' => $plan->id]);

    $add($crm)->assertHasNoFormErrors();
    $add($hosting)->assertHasNoFormErrors();
    $add($otherCrm)->assertHasFormErrors(['plan_id']);
    expect($this->company->subscriptions()->pluck('plan_id')->all())->toBe([$crm->id, $hosting->id]);

    $this->company->currentCrmSubscription()->update(['status' => 'cancelled']);
    $add($otherCrm)->assertHasNoFormErrors();
    expect($this->company->currentCrmSubscription()->plan_id)->toBe($otherCrm->id);
});
