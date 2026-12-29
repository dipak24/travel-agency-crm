<?php

namespace App\Models;

use App\Contracts\PlatformAudited;
use App\Models\Concerns\LogsPlatformActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money received from (or refunded to) a company, for one invoice or as an advance without one.
 */
class CompanyPayment extends Model implements PlatformAudited
{
    use LogsPlatformActivity;

    protected $fillable = [
        'company_id',
        'company_invoice_id',
        'amount',
        'currency',
        'method',
        'type',
        'status',
        'transaction_ref',
        'paid_at',
        'recorded_by',
        'notes',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $payment): void {
            $payment->recorded_by ??= auth('super_admin')->id();
        });

        static::saving(function (self $payment): void {
            // The invoice decides the company, so the two can never disagree.
            if ($payment->company_invoice_id !== null) {
                $payment->company_id = $payment->invoice()->firstOrFail()->company_id;
            }
        });

        static::saved(function (self $payment): void {
            // A payment moved to another invoice changes the balance of both.
            CompanyInvoice::query()
                ->findMany(array_unique(array_filter([$payment->company_invoice_id, $payment->getOriginal('company_invoice_id')])))
                ->each->recalculateStatus();
        });

        static::deleted(function (self $payment): void {
            $payment->invoice()->first()?->recalculateStatus();
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(CompanyInvoice::class, 'company_invoice_id');
    }
}
