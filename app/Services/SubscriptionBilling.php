<?php

namespace App\Services;

use App\Models\CompanyInvoice;
use App\Models\CompanySubscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Drafts the recurring platform invoice for every automatically billed company plan whose
 * `next_billing_at` has passed, then moves `next_billing_at` on by one billing cycle. Run daily by
 * `app:bill-subscriptions`. A super admin reviews and issues the drafts.
 *
 * - Plans billed manually are never invoiced here.
 * - One invoice per billing period; missed periods (the scheduler was down) are caught up, up to
 *   MAX_PERIODS_PER_RUN per subscription per run.
 * - The subscription row is locked while it is billed, so overlapping runs can't double-bill.
 * - Free plans (price 0) just advance the date — no zero-value invoices.
 * - Subscriptions with no `next_billing_at` yet start billing now — never retroactively — or, for a
 *   CRM plan, at the end of the tenant's trial.
 * - Cancelled/ended subscriptions and deleted companies are skipped. A suspended or deleted tenant
 *   pauses only its company's CRM plan; hosting, domain and other plans keep billing.
 */
class SubscriptionBilling
{
    public const MAX_PERIODS_PER_RUN = 12;

    public const PAYMENT_TERMS_DAYS = 14;

    /**
     * @return int the number of invoices created
     */
    public function billDue(): int
    {
        $this->scheduleFirstBilling();

        $created = 0;

        $dueIds = CompanySubscription::query()
            ->where('billing_mode', CompanySubscription::AUTOMATIC)
            ->whereIn('status', ['trialing', 'active', 'past_due'])
            ->whereNotNull('next_billing_at')
            ->where('next_billing_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->pluck('id');

        foreach ($dueIds as $subscriptionId) {
            $created += $this->bill($subscriptionId);
        }

        return $created;
    }

    public static function firstBillingDate(?Tenant $tenant): CarbonInterface
    {
        $trialEndsAt = $tenant?->trial_ends_at;

        return $trialEndsAt !== null && $trialEndsAt->isFuture() ? $trialEndsAt : now();
    }

    private function scheduleFirstBilling(): void
    {
        CompanySubscription::query()
            ->with(['plan', 'company.tenant'])
            ->where('billing_mode', CompanySubscription::AUTOMATIC)
            ->whereNull('next_billing_at')
            ->whereIn('status', ['trialing', 'active', 'past_due'])
            ->get()
            ->each(function (CompanySubscription $subscription): void {
                $tenant = $subscription->plan?->type === SubscriptionPlan::TYPE_CRM ? $subscription->company?->tenant : null;

                $subscription->forceFill(['next_billing_at' => self::firstBillingDate($tenant)])->saveQuietly();
            });
    }

    private function bill(int $subscriptionId): int
    {
        return DB::transaction(function () use ($subscriptionId): int {
            $subscription = CompanySubscription::query()
                ->with(['plan', 'company'])
                ->lockForUpdate()
                ->find($subscriptionId);

            if ($subscription === null || $subscription->plan === null || $subscription->company->trashed() || $this->isPaused($subscription)) {
                return 0;
            }

            $created = 0;
            $periods = 0;

            while ($subscription->next_billing_at !== null && $subscription->next_billing_at->lte(now()) && $periods < self::MAX_PERIODS_PER_RUN) {
                $periodStart = $subscription->next_billing_at->copy();
                $nextBillingAt = $this->addCycle($periodStart, $subscription->plan->billing_cycle);

                if ($subscription->plan->price > 0) {
                    $this->createInvoice($subscription, $periodStart, $nextBillingAt->copy()->subDay());
                    $created++;
                }

                $subscription->forceFill(['next_billing_at' => $nextBillingAt])->saveQuietly();
                $periods++;
            }

            return $created;
        });
    }

    private function isPaused(CompanySubscription $subscription): bool
    {
        if ($subscription->plan->type !== SubscriptionPlan::TYPE_CRM) {
            return false;
        }

        // A company billed for the CRM before its tenant is set up has nothing to pause.
        $tenant = $subscription->company->tenant()->withTrashed()->first();

        return $tenant !== null && ($tenant->trashed() || $tenant->status === 'suspended');
    }

    private function createInvoice(CompanySubscription $subscription, Carbon $periodStart, Carbon $periodEnd): void
    {
        $plan = $subscription->plan;
        $cycle = $plan->billing_cycle === 'yearly' ? 'Yearly' : 'Monthly';

        $invoice = CompanyInvoice::query()->create([
            'company_id' => $subscription->company_id,
            'company_subscription_id' => $subscription->getKey(),
            'status' => 'draft',
            'currency' => $plan->currency,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(self::PAYMENT_TERMS_DAYS)->toDateString(),
        ]);

        $invoice->items()->create([
            'type' => $plan->type === SubscriptionPlan::TYPE_CRM ? 'subscription' : $plan->type,
            'description' => "{$plan->name} — {$cycle} ({$periodStart->format('M j, Y')} – {$periodEnd->format('M j, Y')})",
            'qty' => 1,
            'unit_price' => $plan->price,
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
        ]);

        $invoice->refreshTotals();
    }

    private function addCycle(Carbon $date, string $billingCycle): Carbon
    {
        return $billingCycle === 'yearly' ? $date->copy()->addYearNoOverflow() : $date->copy()->addMonthNoOverflow();
    }
}
