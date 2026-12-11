<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lead extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'customer_id', 'source', 'origin', 'destination', 'trip_type',
        'pax_count', 'budget_range', 'status', 'assigned_staff_id',
        'follow_up_date', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'pax_count' => 'integer',
            'follow_up_date' => 'date',
            'opened_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Lead $lead): void {
            if ($lead->opened_at === null && auth('tenant')->check()) {
                $lead->opened_at = now();
            }
        });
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

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(TenantUser::class, 'assigned_staff_id');
    }

    public function customFields(): HasMany
    {
        return $this->hasMany(LeadCustomField::class)->orderBy('sort_order')->orderBy('id');
    }
}
