<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPhoneNumbers;
use App\Models\Concerns\NormalisesEmail;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An enquiry. It keeps the enquirer's own contact details and has no customer account until it is
 * converted into a booking, unless a customer with the same email already exists (see
 * App\Services\LeadConversion).
 */
class Lead extends Model
{
    use BelongsToTenant, HasPhoneNumbers, NormalisesEmail;

    protected $fillable = [
        'tenant_id', 'customer_id', 'full_name', 'email', 'mobile_dial_code', 'mobile_number', 'country_id', 'source', 'origin', 'destination', 'trip_type',
        'pax_count', 'budget_range', 'status', 'assigned_staff_id',
        'follow_up_date', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'pax_count' => 'integer',
            'follow_up_date' => 'date',
            'opened_at' => 'datetime',
            'mobile_is_verified' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Lead $lead): void {
            $lead->linkCustomerByEmail();
            $lead->fillContactFromCustomer();
        });

        static::updating(function (Lead $lead): void {
            if ($lead->opened_at === null && auth('tenant')->check()) {
                $lead->opened_at = now();
            }
        });
    }

    public function phonePrefixes(): array
    {
        return ['mobile'];
    }

    public function contactName(): string
    {
        return $this->full_name ?: $this->customer?->full_name ?: $this->email ?: "Lead #{$this->getKey()}";
    }

    private function linkCustomerByEmail(): void
    {
        if ($this->customer_id !== null || blank($this->email) || ($this->exists && ! $this->isDirty('email'))) {
            return;
        }

        $this->customer_id = Customer::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $this->tenant_id ?? app(TenantContext::class)->id())
            ->where('email', $this->email)
            ->value('id');
    }

    /**
     * A lead staff create for a known customer starts with that customer's details.
     */
    private function fillContactFromCustomer(): void
    {
        if ($this->exists || $this->customer_id === null || $this->customer === null) {
            return;
        }

        $this->full_name ??= $this->customer->full_name;
        $this->email ??= $this->customer->email;

        if ($this->mobile_number === null) {
            $this->mobile_dial_code = $this->customer->mobile_dial_code;
            $this->mobile_number = $this->customer->mobile_number;
        }
    }

    /**
     * Records that a staff member has seen the lead, so it is no longer listed as new. Not a
     * change to the lead itself, so `updated_at` is left alone.
     */
    public function markAsOpened(): void
    {
        if ($this->opened_at !== null) {
            return;
        }

        $this->timestamps = false;
        $this->forceFill(['opened_at' => now()])->save();
        $this->timestamps = true;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(TenantUser::class, 'assigned_staff_id');
    }

    public function customFields(): HasMany
    {
        return $this->hasMany(LeadCustomField::class)->orderBy('sort_order')->orderBy('id');
    }
}
