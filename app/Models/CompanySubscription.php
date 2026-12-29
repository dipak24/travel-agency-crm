<?php

namespace App\Models;

use App\Contracts\PlatformAudited;
use App\Models\Concerns\LogsPlatformActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A plan assigned to a company.
 */
class CompanySubscription extends Model implements PlatformAudited
{
    use LogsPlatformActivity;

    public const AUTOMATIC = 'automatic';

    public const MANUAL = 'manual';

    protected $fillable = ['company_id', 'plan_id', 'billing_mode', 'status', 'starts_at', 'ends_at', 'next_billing_at'];

    protected $attributes = ['billing_mode' => self::AUTOMATIC];

    protected static function booted(): void
    {
        static::saving(function (self $subscription): void {
            if ($subscription->billing_mode === self::MANUAL) {
                $subscription->next_billing_at = null;
            }
        });
    }

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'next_billing_at' => 'datetime'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }
}
