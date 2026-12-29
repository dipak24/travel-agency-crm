<?php

namespace App\Models;

use App\Contracts\PlatformAudited;
use App\Models\Concerns\DeletesReplacedFiles;
use App\Models\Concerns\HasPhoneNumbers;
use App\Models\Concerns\LogsPlatformActivity;
use App\Services\PublicCatalogCache;
use App\Support\CorsOrigin;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model implements PlatformAudited
{
    /** @use HasFactory<TenantFactory> */
    use DeletesReplacedFiles, HasFactory, HasPhoneNumbers, LogsPlatformActivity, SoftDeletes;

    public const EMAIL_REQUIRED_MESSAGE = 'Enter a public contact email or a notification email.';

    public static function fileColumns(): array
    {
        return ['logo' => 'public', 'favicon' => 'public'];
    }

    protected $fillable = [
        'company_id', 'name', 'slug', 'status', 'dashboard_enabled', 'public_site_enabled', 'address', 'phone_dial_code', 'phone_number',
        'mobile_dial_code', 'mobile_number',
        'contact_email', 'notification_email', 'timezone', 'currency', 'logo', 'favicon', 'primary_color', 'secondary_color', 'trial_ends_at',
        'reminder_settings', 'review_settings', 'allowed_origins',
    ];

    protected $attributes = ['dashboard_enabled' => true, 'public_site_enabled' => true];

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
            'dashboard_enabled' => 'boolean', 'public_site_enabled' => 'boolean',
            'trial_ends_at' => 'datetime', 'reminder_settings' => 'array', 'review_settings' => 'array', 'allowed_origins' => 'array',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    public function users(): HasMany
    {
        return $this->hasMany(TenantUser::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    /**
     * The company's latest CRM plan, which decides this tenant's features. Its hosting, domain and
     * other plans are billing only.
     */
    public function activeSubscription(): HasOne
    {
        return $this->hasOne(CompanySubscription::class, 'company_id', 'company_id')
            ->ofMany(['id' => 'max'], fn (Builder $query) => $query->whereHas('plan', fn (Builder $plan) => $plan->crm()));
    }

    /**
     * Where every alert to the agency goes (bookings, inquiries, customer messages, reminders): its
     * notification email, else its contact email, else its owner's login email.
     */
    public function notificationEmail(): ?string
    {
        return $this->notification_email ?: $this->contact_email ?: $this->users()->withoutGlobalScopes()
            ->where('status', 'active')
            ->oldest('id')
            ->value('email');
    }

    public function bookings(): HasMany
    {
        // Tenant-owned models are scoped to the current TenantContext by default (see
        // BelongsToTenant), but the admin dashboard's widgets read every tenant's with no
        // context set. This relation's own tenant_id constraint is correct regardless.
        return $this->hasMany(Booking::class)->withoutGlobalScopes();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->withoutGlobalScopes();
    }
}
