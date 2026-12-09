<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Payment extends Model
{
    use BelongsToTenant, LogsActivity;

    protected $fillable = [
        'tenant_id',
        'invoice_id',
        'amount',
        'bank_charge_amount',
        'currency',
        'method',
        'type',
        'status',
        'transaction_ref',
        'paid_at',
        'reconciled_at',
    ];

    /**
     * Every status a payment can be in. Only `completed` counts towards what an invoice has been
     * paid; the others keep a record of attempts that didn't take money (an online card payment
     * the bank declined, the customer cancelled, or that timed out).
     *
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            'pending' => 'Pending',
            'completed' => 'Completed',
            'failed' => 'Failed',
            'declined' => 'Declined',
            'cancelled' => 'Cancelled',
            'expired' => 'Expired',
            'voided' => 'Voided',
            'refunded' => 'Refunded',
        ];
    }

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            'completed' => 'success',
            'failed', 'declined' => 'danger',
            'refunded' => 'warning',
            'cancelled', 'expired', 'voided' => 'gray',
            default => 'info',
        };
    }

    protected static function booted(): void
    {
        static::saved(function (self $payment): void {
            $payment->invoice()->withoutGlobalScopes()->first()?->recalculateStatus();
        });

        static::deleted(function (self $payment): void {
            $payment->invoice()->withoutGlobalScopes()->first()?->recalculateStatus();
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'bank_charge_amount' => 'integer',
            'paid_at' => 'datetime',
            'reconciled_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('payment')
            ->logFillable()
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
