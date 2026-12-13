<?php

namespace App\Models;

use App\Enums\SubscriberStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPhoneNumbers;
use App\Models\Concerns\NormalisesEmail;
use App\Services\Subscriptions;
use App\Support\TenantContext;
use Database\Factories\SubscriberFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Someone who asked for the agency's marketing email. `status` and the subscribe/unsubscribe dates
 * only change through App\Services\Subscriptions, which keeps the agency's opt-out list
 * (email_unsubscribes) in step.
 */
class Subscriber extends Model
{
    /** @use HasFactory<SubscriberFactory> */
    use BelongsToTenant, HasFactory, HasPhoneNumbers, LogsActivity, NormalisesEmail;

    public const NAME_MAX_LENGTH = 150;

    protected $fillable = ['tenant_id', 'full_name', 'email', 'country_id', 'mobile_dial_code', 'mobile_number'];

    protected $hidden = ['unsubscribe_token'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => 'active'];

    protected static function booted(): void
    {
        static::creating(function (Subscriber $subscriber): void {
            $subscriber->unsubscribe_token ??= Str::random(64);
        });

        // An address on the agency's opt-out list is never (re)added as active.
        static::saving(function (Subscriber $subscriber): void {
            if ($subscriber->exists && ! $subscriber->isDirty('email')) {
                return;
            }

            $tenantId = $subscriber->tenant_id ?? app(TenantContext::class)->id();

            if ($subscriber->status === SubscriberStatus::Active && app(Subscriptions::class)->isSuppressed($tenantId, $subscriber->email)) {
                $subscriber->status = SubscriberStatus::Unsubscribed;
                $subscriber->unsubscribed_at = now();
            } elseif ($subscriber->status === SubscriberStatus::Active) {
                $subscriber->subscribed_at ??= now();
            }
        });
    }

    public function phonePrefixes(): array
    {
        return ['mobile'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('subscriber')
            ->logOnly(['full_name', 'email', 'status'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    protected function casts(): array
    {
        return [
            'status' => SubscriberStatus::class,
            'subscribed_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
            'mobile_is_verified' => 'boolean',
        ];
    }
}
