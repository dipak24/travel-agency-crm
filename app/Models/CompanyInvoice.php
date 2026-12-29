<?php

namespace App\Models;

use App\Contracts\PlatformAudited;
use App\Models\Concerns\HasPhoneNumbers;
use App\Models\Concerns\LogsPlatformActivity;
use App\Models\Concerns\TracksInvoicePayments;
use App\Services\PlatformSequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An invoice from the platform to a company. The billed_* columns are the customer's details as
 * they were when it was written; the company can change later without changing the invoice.
 */
class CompanyInvoice extends Model implements PlatformAudited
{
    use HasPhoneNumbers, LogsPlatformActivity, SoftDeletes, TracksInvoicePayments;

    /**
     * Issued, with money still owed.
     */
    public const UNSETTLED = ['issued', 'partially_paid', 'overdue'];

    protected $fillable = [
        'company_id',
        'company_subscription_id',
        'invoice_no',
        'status',
        'billed_name',
        'billed_pan_number',
        'billed_email',
        'billed_phone_dial_code',
        'billed_phone_number',
        'billed_address',
        'currency',
        'subtotal',
        'tax',
        'discount',
        'total',
        'issue_date',
        'due_date',
        'notes',
        'issued_by',
    ];

    protected $attributes = [
        'status' => 'draft', 'currency' => 'USD', 'subtotal' => 0, 'tax' => 0, 'discount' => 0, 'total' => 0,
    ];

    protected static function booted(): void
    {
        static::creating(function (self $invoice): void {
            if (blank($invoice->invoice_no)) {
                $year = now()->year;
                $invoice->invoice_no = sprintf('PB-%d-%04d', $year, app(PlatformSequence::class)->next("company-invoices-{$year}"));
            }

            if (blank($invoice->billed_name)) {
                $invoice->fill($invoice->company()->firstOrFail()->billedDetails());
            }

            $invoice->issue_date ??= now()->toDateString();
            $invoice->issued_by ??= auth('super_admin')->id();
        });
    }

    protected function casts(): array
    {
        return [
            'subtotal' => 'integer',
            'tax' => 'integer',
            'discount' => 'integer',
            'total' => 'integer',
            'issue_date' => 'date',
            'due_date' => 'date',
        ];
    }

    public function phonePrefixes(): array
    {
        return ['billed_phone'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(CompanySubscription::class, 'company_subscription_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CompanyInvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CompanyPayment::class);
    }

    protected function isPastDue(): bool
    {
        return $this->due_date !== null && $this->due_date->lt(today());
    }

    /**
     * Sends a draft live. A draft reviewed after its issue date is dated today and keeps its
     * payment terms, so a late review never makes it overdue.
     */
    public function issue(): void
    {
        if ($this->status !== 'draft') {
            return;
        }

        $daysLate = (int) $this->issue_date->diffInDays(today());

        if ($daysLate > 0) {
            $this->issue_date = today();
            $this->due_date = $this->due_date?->copy()->addDays($daysLate);
        }

        $this->status = 'issued';
        $this->save();
        $this->recalculateStatus();
    }

    /**
     * Recompute subtotal/total from the current line items, then the status that follows from
     * them. Called after items are synced from the admin form, since totals aren't form fields.
     */
    public function refreshTotals(): void
    {
        $subtotal = (int) $this->items()->sum('total');

        $this->update([
            'subtotal' => $subtotal,
            'total' => max(0, $subtotal + $this->tax - $this->discount),
        ]);

        $this->recalculateStatus();
    }
}
