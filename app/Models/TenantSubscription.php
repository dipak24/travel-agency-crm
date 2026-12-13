<?php

namespace App\Models;

use App\Contracts\PlatformBillingRecord;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\LogsPlatformActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantSubscription extends Model implements PlatformBillingRecord
{
    use BelongsToTenant, LogsPlatformActivity;

    protected $fillable = ['tenant_id', 'plan_id', 'status', 'starts_at', 'ends_at', 'next_billing_at'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'next_billing_at' => 'datetime'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }
}
