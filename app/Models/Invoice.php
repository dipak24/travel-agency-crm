<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPhoneNumbers;
use App\Models\Concerns\TracksInvoicePayments;
use App\Services\BookingPricing;
use App\Services\GiftVoucherPurchase;
use App\Services\TenantSequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Invoice extends Model
{
    use BelongsToTenant, HasPhoneNumbers, LogsActivity, SoftDeletes, TracksInvoicePayments;

    public const PURPOSE_GIFT_VOUCHER_PURCHASE = 'gift_voucher_purchase';

    protected $fillable = [
        'tenant_id',
        'booking_id',
        'customer_id',
        'invoice_no',
        'amount',
        'tax',
        'discount',
        'total',
        'currency',
        'status',
        'purpose',
        'due_date',
        'issued_by',
        'purchaser_first_name',
        'purchaser_last_name',
        'purchaser_email',
        'purchaser_mobile_dial_code',
        'purchaser_mobile_number',
    ];

    public function phonePrefixes(): array
    {
        return ['purchaser_mobile'];
    }

    /**
     * A gift voucher must be bought with real money — promo codes and other gift vouchers can
     * never be applied to its invoice (InvoicePromoRedemption / InvoiceGiftVoucherRedemption).
     */
    public function isGiftVoucherPurchase(): bool
    {
        return $this->purpose === self::PURPOSE_GIFT_VOUCHER_PURCHASE;
    }

    protected static function booted(): void
    {
        static::creating(function (self $invoice): void {
            if (blank($invoice->currency)) {
                $invoice->currency = Tenant::query()->whereKey($invoice->tenant_id)->value('currency') ?? 'USD';
            }

            if (blank($invoice->invoice_no)) {
                $invoice->invoice_no = $invoice->generateInvoiceNumber();
            }
        });

        // Freeze the booking's price summary once the invoice leaves draft, so what was issued
        // still reads the same after the booking changes.
        static::saving(function (self $invoice): void {
            if ($invoice->booking_breakdown === null && ! in_array($invoice->status, [null, 'draft', 'cancelled'], true)) {
                $invoice->booking_breakdown = $invoice->liveBookingBreakdown();
            }
        });

        static::updated(function (self $invoice): void {
            if ($invoice->wasChanged('status') && $invoice->status === 'paid' && $invoice->purpose === 'gift_voucher_purchase') {
                app(GiftVoucherPurchase::class)->fulfill($invoice);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'tax' => 'integer',
            'discount' => 'integer',
            'total' => 'integer',
            'due_date' => 'date',
            'purchaser_mobile_is_verified' => 'boolean',
            'booking_breakdown' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function giftVouchers(): HasMany
    {
        return $this->hasMany(GiftVoucher::class, 'source_invoice_id');
    }

    /**
     * The booking price summary to print on this invoice: as issued, or current while a draft.
     *
     * @return ?list<array{label: string, detail: ?string, value: string, strong: bool, saving: bool}>
     */
    public function bookingBreakdown(): ?array
    {
        return $this->booking_breakdown ?? $this->liveBookingBreakdown();
    }

    /**
     * @return ?list<array{label: string, detail: ?string, value: string, strong: bool, saving: bool}>
     */
    public function liveBookingBreakdown(): ?array
    {
        $booking = $this->booking_id === null ? null : $this->booking()->first();

        return $booking === null || (int) $booking->per_person_price === 0
            ? null
            : app(BookingPricing::class)->quoteFor($booking)->rows($this->currency ?? '');
    }

    public function purchaserName(): ?string
    {
        return trim("{$this->purchaser_first_name} {$this->purchaser_last_name}") ?: null;
    }

    public function generateInvoiceNumber(): string
    {
        $tenant = $this->tenant()->first() ?? Tenant::query()->find($this->tenant_id);
        $tenantSlug = Str::slug($tenant?->slug ?? 'invoice', '');
        $prefix = strtoupper($tenantSlug ?: 'INV');
        $year = now()->year;
        $format = fn (int $number): string => sprintf('%s-%s-%04d', $prefix, $year, $number);

        return $format(app(TenantSequence::class)->next(
            (int) $this->tenant_id,
            'invoice_sequences',
            "customer-{$year}",
            fn (int $number): bool => static::withoutGlobalScopes()
                ->where('tenant_id', $this->tenant_id)
                ->where('invoice_no', $format($number))
                ->exists(),
        ));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('invoice')
            ->logFillable()
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
