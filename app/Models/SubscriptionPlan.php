<?php

namespace App\Models;

use App\Contracts\PlatformAudited;
use App\Models\Concerns\LogsPlatformActivity;
use App\Support\Money;
use App\Support\PlanFeatures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model implements PlatformAudited
{
    use LogsPlatformActivity;

    /**
     * Only these plans control a tenant's features (see App\Support\PlanFeatures).
     */
    public const TYPE_CRM = 'crm';

    public const TYPES = [
        self::TYPE_CRM => 'CRM',
        'hosting' => 'Hosting',
        'domain' => 'Domain',
        'other' => 'Other',
    ];

    protected $fillable = ['name', 'type', 'price', 'currency', 'billing_cycle', 'features', 'is_active'];

    protected $attributes = ['type' => self::TYPE_CRM, 'currency' => 'USD', 'billing_cycle' => 'monthly'];

    protected static function booted(): void
    {
        static::saving(function (SubscriptionPlan $plan): void {
            if (is_array($plan->features)) {
                $plan->features = PlanFeatures::withDependencies($plan->features);
            }
        });
    }

    protected function casts(): array
    {
        return ['price' => 'integer', 'features' => 'array', 'is_active' => 'boolean'];
    }

    /**
     * @param  Builder<SubscriptionPlan>  $query
     */
    public function scopeCrm(Builder $query): void
    {
        $query->where('type', self::TYPE_CRM);
    }

    /**
     * For selects: "Hosting Basic — NPR 5,000.00 yearly".
     */
    public function label(): string
    {
        return $this->name.' — '.Money::format($this->price, $this->currency).' '.$this->billing_cycle;
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(CompanySubscription::class, 'plan_id');
    }
}
