<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantPaymentGateway extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'gateway',
        'enabled',
        'credentials',
        'bank_charge_percent',
        'customer_message',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'credentials' => 'encrypted:array',
            'bank_charge_percent' => 'decimal:2',
        ];
    }

    /**
     * The charge added on top of a payment of this many cents.
     */
    public function bankChargeOn(int $amount): int
    {
        return (int) round($amount * (float) $this->bank_charge_percent / 100);
    }

    /**
     * The percentage without trailing zeros, e.g. "4" or "3.5".
     */
    public function bankChargeLabel(): string
    {
        return (string) (float) $this->bank_charge_percent;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
