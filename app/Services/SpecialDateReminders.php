<?php

namespace App\Services;

use App\Filament\Tenant\Resources\CustomerResource;
use App\Models\CustomerSpecialDate;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Notifications\SpecialDateReminder;
use App\Services\Mail\TenantMailer;
use App\Support\AgencySubdomain;
use App\Support\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Tells agency staff that a customer's special date is coming up. The occasion repeats every year
 * on its day and month; `reminded_for_date` records which occurrence was already announced, so each
 * one is announced once even if the daily run was missed for a few days.
 */
class SpecialDateReminders
{
    /**
     * Sends every reminder due today across all active tenants. Returns how many occasions were announced.
     */
    public function sendDue(?CarbonInterface $today = null): int
    {
        $today = ($today ?? now())->copy()->startOfDay();

        return Tenant::query()
            ->where('status', '!=', 'suspended')
            ->get()
            ->sum(fn (Tenant $tenant): int => app(TenantContext::class)->wrap(
                $tenant,
                fn (): int => $this->sendDueForTenant($tenant, $today),
            ));
    }

    /**
     * The next time the day and month of `$date` comes round, on or after `$today`. 29 February
     * falls on 28 February in other years, and a date still in the future has not happened yet.
     */
    public function nextOccurrence(CarbonInterface $date, CarbonInterface $today): CarbonInterface
    {
        if ($date->greaterThanOrEqualTo($today)) {
            return $date->copy()->startOfDay();
        }

        $inYear = fn (int $year): CarbonInterface => $today->copy()
            ->setDate($year, $date->month, 1)
            ->setDay(min($date->day, $today->copy()->setDate($year, $date->month, 1)->daysInMonth))
            ->startOfDay();

        $thisYear = $inYear($today->year);

        return $thisYear->greaterThanOrEqualTo($today) ? $thisYear : $inYear($today->year + 1);
    }

    private function sendDueForTenant(Tenant $tenant, CarbonInterface $today): int
    {
        $dates = CustomerSpecialDate::query()
            ->where('remind', true)
            ->whereNotNull('remind_days_before')
            ->with('customer')
            ->get();

        if ($dates->isEmpty()) {
            return 0;
        }

        $staff = $this->recipients($tenant);

        return $dates->sum(function (CustomerSpecialDate $date) use ($tenant, $today, $staff): int {
            $occurrence = $this->nextOccurrence($date->date, $today);

            if ((int) $today->diffInDays($occurrence) > $date->remind_days_before->value
                || $date->reminded_for_date?->isSameDay($occurrence)) {
                return 0;
            }

            $delivered = $staff
                ->map(fn (TenantUser $user): bool => $this->send($tenant, $user, $date, $occurrence, $today))
                ->contains(true);

            if (! $delivered) {
                return 0;
            }

            $date->forceFill(['reminded_for_date' => $occurrence->toDateString()])->save();

            return 1;
        });
    }

    /**
     * Active staff who look after customers.
     *
     * @return Collection<int, TenantUser>
     */
    private function recipients(Tenant $tenant): Collection
    {
        return TenantUser::query()
            ->where('status', 'active')
            ->get()
            ->filter(fn (TenantUser $user): bool => $user->tenant_id === $tenant->id && $user->hasAnyPermission(['update customers']))
            ->values();
    }

    private function send(Tenant $tenant, TenantUser $user, CustomerSpecialDate $date, CarbonInterface $occurrence, CarbonInterface $today): bool
    {
        return app(TenantMailer::class)->send($tenant->id, $user, new SpecialDateReminder($tenant->id, [
            'user_name' => $user->name,
            'customer_name' => $date->customer->full_name,
            'occasion' => $date->label ?: $date->type->getLabel(),
            'occasion_date' => $occurrence->toFormattedDateString(),
            'days_until' => (int) $today->diffInDays($occurrence),
            'customer_url' => AgencySubdomain::within($tenant, fn (): string => CustomerResource::getUrl('view', ['record' => $date->customer], panel: 'tenant')),
        ]));
    }
}
