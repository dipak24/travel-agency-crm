<?php

namespace App\Models;

use App\Enums\BookingType;
use App\Enums\DocumentType;
use App\Models\Concerns\BelongsToTenant;
use App\Notifications\BookingStatusChanged;
use App\Services\BookingNumberGenerator;
use App\Services\Mail\TenantMailer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Booking extends Model
{
    use BelongsToTenant, HasFactory, LogsActivity, SoftDeletes;

    protected static function booted(): void
    {
        // Through Eloquent, so their files are removed: the database cascade would leave them.
        static::forceDeleting(function (self $booking): void {
            $booking->documents()->withoutGlobalScopes()->get()->each->delete();
        });

        static::creating(function (self $booking): void {
            $booking->booking_number ??= app(BookingNumberGenerator::class)->next((int) $booking->tenant_id);
        });

        // The review request delay counts from the moment the trip was marked completed.
        static::saving(function (self $booking): void {
            if ($booking->isDirty('status')) {
                $booking->completed_at = $booking->status === 'completed' ? now() : null;
            }
        });

        static::updated(function (self $booking): void {
            if ($booking->wasChanged('status')) {
                if ($customer = $booking->customer) {
                    app(TenantMailer::class)->send($booking->tenant_id, $customer, new BookingStatusChanged($booking));
                }
            }
        });
    }

    protected $fillable = [
        'tenant_id', 'lead_id', 'customer_id', 'package_id', 'fixed_departure_id',
        'trip_name', 'booked_itinerary', 'description', 'start_date', 'end_date', 'arrival_date',
        'pax_count', 'status', 'total_amount', 'created_by_staff_id',
        'booking_type', 'duration_days', 'per_person_price', 'base_amount', 'group_discount_tier_id',
        'group_discount_amount', 'inclusions_adjustment', 'addons_amount', 'document_requirements',
        'discount_tiers', 'promo_code', 'promo_discount_type', 'promo_discount_value', 'promo_discount_amount',
        'staff_discount_amount', 'staff_discount_reason', 'surcharge_amount', 'surcharge_reason',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'arrival_date' => 'date',
            'completed_at' => 'datetime',
            'review_requested_at' => 'datetime',
            'review_link_opened_at' => 'datetime',
            'pax_count' => 'integer',
            'total_amount' => 'integer',
            'booking_type' => BookingType::class,
            'duration_days' => 'integer',
            'per_person_price' => 'integer',
            'base_amount' => 'integer',
            'group_discount_amount' => 'integer',
            'inclusions_adjustment' => 'integer',
            'addons_amount' => 'integer',
            'discount_tiers' => 'array',
            'promo_discount_value' => 'integer',
            'promo_discount_amount' => 'integer',
            'staff_discount_amount' => 'integer',
            'surcharge_amount' => 'integer',
            'document_requirements' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function fixedDeparture(): BelongsTo
    {
        return $this->belongsTo(FixedDeparture::class);
    }

    public function createdByStaff(): BelongsTo
    {
        return $this->belongsTo(TenantUser::class, 'created_by_staff_id');
    }

    public function travelers(): HasMany
    {
        return $this->hasMany(BookingTraveler::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function payments(): HasManyThrough
    {
        return $this->hasManyThrough(Payment::class, Invoice::class);
    }

    public function latestReviewLog(): MorphOne
    {
        return $this->morphOne(CommunicationLog::class, 'related')->where('type', 'review_request')->latestOfMany();
    }

    /**
     * @return 'not_sent'|'sent'|'failed'|'opened'
     */
    public function reviewInvitationStatus(): string
    {
        return match (true) {
            $this->review_link_opened_at !== null => 'opened',
            $this->review_requested_at !== null => 'sent',
            $this->latestReviewLog?->status === CommunicationLog::STATUS_FAILED => 'failed',
            default => 'not_sent',
        };
    }

    /**
     * Narrows to a reviewInvitationStatus(); any other value matches every booking.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithReviewInvitation(Builder $query, string $status): void
    {
        $failed = fn (Builder $log): Builder => $log->where('status', CommunicationLog::STATUS_FAILED);

        match ($status) {
            'opened' => $query->whereNotNull('review_link_opened_at'),
            'sent' => $query->whereNull('review_link_opened_at')->whereNotNull('review_requested_at'),
            'failed' => $query->whereNull('review_link_opened_at')->whereNull('review_requested_at')->whereHas('latestReviewLog', $failed),
            'not_sent' => $query->whereNull('review_link_opened_at')->whereNull('review_requested_at')->whereDoesntHave('latestReviewLog', $failed),
            default => null,
        };
    }

    public function messages(): HasMany
    {
        return $this->hasMany(BookingMessage::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(BookingDocument::class);
    }

    public function addons(): HasMany
    {
        return $this->hasMany(BookingAddon::class);
    }

    public function includeExcludes(): HasMany
    {
        return $this->hasMany(BookingIncludeExclude::class);
    }

    /**
     * Required/optional flag per document type for this booking: the booking's own copy (which CST
     * can change), else the platform defaults.
     *
     * @return array<string, bool>
     */
    public function documentRequirements(): array
    {
        return DocumentType::normalizeRequirements(array_merge(DocumentType::defaultRequirements(), array_map('boolval', $this->document_requirements ?? [])));
    }

    /**
     * Puts the person who booked on the traveller list when nobody is on it yet, so there is
     * someone to file documents under.
     */
    public function ensureLeadTraveller(): void
    {
        $customer = $this->customer;

        if ($customer === null || $this->travelers()->exists()) {
            return;
        }

        $this->travelers()->create([
            'name' => $customer->full_name,
            'email' => $customer->email,
            'mobile_dial_code' => $customer->mobile_dial_code,
            'mobile_number' => $customer->mobile_number,
            'dob' => $customer->date_of_birth,
            'nationality_id' => $customer->nationality_id,
            'passport_no' => $customer->passport_no,
            'address' => $customer->address,
        ]);
    }

    /**
     * @return array<int, string>
     */
    public function requiredDocumentTypes(): array
    {
        return array_keys(array_filter($this->documentRequirements()));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('booking')
            ->logFillable()
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
