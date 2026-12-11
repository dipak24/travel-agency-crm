<?php

namespace App\Models;

use App\Contracts\PlatformAudited;
use App\Models\Concerns\HasPhoneNumbers;
use App\Models\Concerns\LogsPlatformActivity;
use Database\Factories\SuperAdminFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class SuperAdmin extends Authenticatable implements FilamentUser, PlatformAudited
{
    /** @use HasFactory<SuperAdminFactory> */
    use HasFactory, HasPhoneNumbers, HasRoles, LogsPlatformActivity, Notifiable;

    protected $fillable = ['name', 'email', 'mobile_dial_code', 'mobile_number', 'password', 'status', 'avatar'];

    protected $hidden = ['password', 'remember_token'];

    public function phonePrefixes(): array
    {
        return ['mobile'];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->status === 'active' && $panel->getId() === 'admin';
    }

    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime', 'password' => 'hashed', 'mobile_is_verified' => 'boolean'];
    }
}
