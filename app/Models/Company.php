<?php

namespace App\Models;

use App\Contracts\PlatformAudited;
use App\Models\Concerns\DeletesReplacedFiles;
use App\Models\Concerns\HasPhoneNumbers;
use App\Models\Concerns\LogsPlatformActivity;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Every customer the platform bills, whether or not it uses the CRM. Plans, invoices and
 * transactions belong here; a Tenant is added only when the company needs a login or a site.
 */
class Company extends Model implements PlatformAudited
{
    /** @use HasFactory<CompanyFactory> */
    use DeletesReplacedFiles, HasFactory, HasPhoneNumbers, LogsPlatformActivity, SoftDeletes;

    protected $fillable = ['name', 'pan_number', 'email', 'phone_dial_code', 'phone_number', 'address', 'logo', 'currency', 'notes'];

    protected $attributes = ['currency' => 'USD'];

    public static function fileColumns(): array
    {
        return ['logo' => 'public'];
    }

    public function phonePrefixes(): array
    {
        return ['phone'];
    }

    public function tenant(): HasOne
    {
        return $this->hasOne(Tenant::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(CompanySubscription::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(CompanyInvoice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CompanyPayment::class);
    }

    /**
     * The one CRM plan a company may have at a time (cancelled ones don't count).
     */
    public function currentCrmSubscription(): ?CompanySubscription
    {
        return $this->subscriptions()
            ->where('status', '!=', 'cancelled')
            ->whereHas('plan', fn (Builder $query) => $query->crm())
            ->latest('id')
            ->first();
    }

    /**
     * The customer details an invoice keeps its own copy of.
     *
     * @return array<string, ?string>
     */
    public function billedDetails(): array
    {
        return [
            'billed_name' => $this->name,
            'billed_pan_number' => $this->pan_number,
            'billed_email' => $this->email,
            'billed_phone_dial_code' => $this->phone_dial_code,
            'billed_phone_number' => $this->phone_number,
            'billed_address' => $this->address,
        ];
    }

    /**
     * What the company still owes on its issued invoices.
     *
     * @return array<string, int> currency => cents
     */
    public function outstandingByCurrency(): array
    {
        return $this->invoices()
            ->whereIn('status', CompanyInvoice::UNSETTLED)
            ->get()
            ->groupBy('currency')
            ->map(fn ($invoices): int => $invoices->sum(fn (CompanyInvoice $invoice): int => $invoice->balanceDue()))
            ->all();
    }

    /**
     * Money received that isn't linked to an invoice yet, less refunds.
     *
     * @return array<string, int> currency => cents
     */
    public function unallocatedByCurrency(): array
    {
        return $this->payments()
            ->whereNull('company_invoice_id')
            ->where('status', 'completed')
            ->get()
            ->groupBy('currency')
            ->map(fn ($payments): int => $payments->sum(fn (CompanyPayment $payment): int => $payment->type === 'refund' ? -$payment->amount : $payment->amount))
            ->filter()
            ->all();
    }
}
