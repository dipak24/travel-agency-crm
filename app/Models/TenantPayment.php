<?php

namespace App\Models;

use App\Contracts\PlatformBillingRecord;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\LogsPlatformActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantPayment extends Model implements PlatformBillingRecord
{
    use BelongsToTenant, LogsPlatformActivity;

    protected $fillable = [
        'tenant_id',
        'tenant_invoice_id',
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
            'paid_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(TenantInvoice::class, 'tenant_invoice_id');
    }
}
