<?php

namespace App\Models;

use App\Enums\ManualPaymentType;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\TenantPaymentMethodFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A way the agency takes money outside the online gateways (bank account, cheque, wallet…),
 * shown to customers on the manual payment details page.
 */
class TenantPaymentMethod extends Model
{
    /** @use HasFactory<TenantPaymentMethodFactory> */
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id',
        'type',
        'title',
        'currency',
        'details',
        'instructions',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'type' => ManualPaymentType::class,
            'details' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * The methods a customer may be shown. A method without a currency takes any; with a currency
     * given, methods in other currencies are left out.
     */
    public function scopeShownToCustomers(Builder $query, ?string $currency = null): void
    {
        $query->where('is_active', true)
            ->when($currency !== null, fn (Builder $query) => $query->where(
                fn (Builder $query) => $query->whereNull('currency')->orWhere('currency', $currency),
            ))
            ->orderBy('sort_order')
            ->orderBy('id');
    }
}
