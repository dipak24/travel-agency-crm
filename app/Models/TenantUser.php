<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\AgencySubdomain;
use Database\Factories\TenantUserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class TenantUser extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<TenantUserFactory> */
    use BelongsToTenant, HasFactory, HasRoles, Notifiable;

    protected $fillable = [
        'tenant_id', 'name', 'email', 'password', 'status',
        'designation', 'department', 'joining_date',
    ];

    protected $hidden = ['password', 'remember_token'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function assignedLeads(): HasMany
    {
        return $this->hasMany(Lead::class, 'assigned_staff_id');
    }

    public function createdBookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'created_by_staff_id');
    }

    /**
     * On an agency subdomain, only that agency's own staff get in, and nobody does while the
     * platform admin has the agency's dashboard switched off.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        $agency = app(AgencySubdomain::class)->get();

        return $this->status === 'active'
            && $panel->getId() === 'tenant'
            && ($agency === null || $agency->getKey() === $this->tenant_id)
            && $this->tenant?->status !== 'suspended'
            && $this->tenant?->dashboard_enabled !== false;
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'joining_date' => 'date',
            'password' => 'hashed',
        ];
    }
}
