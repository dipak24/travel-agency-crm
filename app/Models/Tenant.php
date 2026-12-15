<?php

namespace App\Models;

use App\Contracts\PlatformAudited;
use App\Models\Concerns\HasPhoneNumbers;
use App\Models\Concerns\LogsPlatformActivity;
use App\Services\PublicCatalogCache;
use App\Support\CorsOrigin;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model implements PlatformAudited
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory, HasPhoneNumbers, LogsPlatformActivity, SoftDeletes;

    protected $fillable = [
        'name', 'slug', 'status', 'address', 'phone_dial_code', 'phone_number',
        'mobile_dial_code', 'mobile_number',
        'billing_email', 'timezone', 'currency', 'logo', 'favicon', 'primary_color', 'secondary_color', 'trial_ends_at',
        'reminder_settings', 'review_settings', 'allowed_origins',
    ];

    public function phonePrefixes(): array
    {
        return ['phone', 'mobile'];
    }

    protected static function booted(): void
    {
        static::saving(function (Tenant $tenant): void {
            if ($tenant->isDirty('allowed_origins')) {
                $tenant->allowed_origins = CorsOrigin::normaliseAll($tenant->allowed_origins);
            }
        });

        // Public API responses embed the tenant's currency, so a settings change must invalidate them.
        static::saved(fn (Tenant $tenant) => app(PublicCatalogCache::class)->flush($tenant->id));
    }

    protected function casts(): array
    {
        return [
            'trial_ends_at' => 'datetime', 'reminder_settings' => 'array', 'review_settings' => 'array', 'allowed_origins' => 'array',
            'phone_is_verified' => 'boolean', 'mobile_is_verified' => 'boolean',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(TenantUser::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(TenantSubscription::class);
    }

    public function paymentGateways(): HasMany
    {
        return $this->hasMany(TenantPaymentGateway::class);
    }

    public function mailSetting(): HasOne
    {
        return $this->hasOne(TenantMailSetting::class);
    }

    public function activeSubscription(): HasOne
    {
        // Tenant-owned models are scoped to the current TenantContext by
        // default (see BelongsToTenant), but the admin panel manages every
        // tenant's subscription with no tenant context set — bypass that
        // scope here since this relation's own tenant_id constraint is
        // already correct regardless of context.
        return $this->hasOne(TenantSubscription::class)->withoutGlobalScopes()->latestOfMany();
    }

    public function tenantInvoices(): HasMany
    {
        // Same cross-tenant admin-panel need as activeSubscription() above.
        return $this->hasMany(TenantInvoice::class)->withoutGlobalScopes();
    }

    public function bookings(): HasMany
    {
        // Same cross-tenant admin-panel need as activeSubscription() above —
        // used by the admin dashboard's platform-wide/top-tenant widgets.
        return $this->hasMany(Booking::class)->withoutGlobalScopes();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->withoutGlobalScopes();
    }
}
