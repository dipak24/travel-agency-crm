<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\PlanFeatures;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class BookingAddon extends Model
{
    use BelongsToTenant, LogsActivity;

    /**
     * Add-ons only count toward the booking total once staff approve them: a customer's portal
     * request doesn't change the price until then.
     */
    public const BILLABLE_STATUSES = ['approved', 'booked'];

    protected static function booted(): void
    {
        static::saving(fn (self $addon) => $addon->ensureServiceIsInPlan());

        // Deciding the add-on anywhere (e.g. in the booking's Add-ons tab) settles its request.
        static::updated(function (self $addon): void {
            if ($addon->wasChanged('status') && $addon->status !== 'requested') {
                BookingMessage::query()
                    ->where('booking_addon_id', $addon->getKey())
                    ->whereIn('status', ['pending', 'reviewed'])
                    ->update(['status' => in_array($addon->status, self::BILLABLE_STATUSES, true) ? 'approved' : 'rejected']);
            }
        });

        static::creating(function (self $addon): void {
            if (blank($addon->name) && $addon->service_id !== null) {
                $addon->name = (string) Service::query()->whereKey($addon->service_id)->value('name');
            }
        });
    }

    protected $fillable = [
        'tenant_id',
        'booking_id',
        'service_id',
        'name',
        'unit_price',
        'price',
        'quantity',
        'status',
        'added_by',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'integer',
            'price' => 'integer',
            'quantity' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * The add-on's name as booked: a snapshot of the service name, or CST's own text for a custom
     * add-on that isn't in the services list.
     */
    public function label(): string
    {
        return $this->name ?: ($this->service?->name ?? 'Add-on');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('booking_addon')
            ->logFillable()
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * The backstop behind every add-on picker: a service can only be newly attached to a booking
     * while the plan includes Services. Existing lines stay editable.
     */
    private function ensureServiceIsInPlan(): void
    {
        if ($this->service_id !== null && $this->isDirty('service_id') && ! PlanFeatures::allows(app(TenantContext::class)->get(), PlanFeatures::SERVICES)) {
            throw new LogicException(PlanFeatures::message(PlanFeatures::SERVICES));
        }
    }
}
