<?php

namespace App\Models;

use App\Contracts\PlatformAudited;
use App\Models\Concerns\LogsPlatformActivity;
use App\Support\PlanFeatures;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model implements PlatformAudited
{
    use LogsPlatformActivity;

    protected $fillable = ['name', 'price', 'billing_cycle', 'features', 'is_active'];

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

    public function subscriptions(): HasMany
    {
        return $this->hasMany(TenantSubscription::class, 'plan_id');
    }
}
