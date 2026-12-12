<?php

namespace App\Support;

use App\Models\TenantUser;
use Spatie\Permission\Models\Permission;

/**
 * The `manage communications` check shared by the subscriber list, email log and review
 * invitations.
 * Until permissions are seeded, only the Tenant Owner has it.
 */
class CommunicationAccess
{
    public static function allows(?TenantUser $user): bool
    {
        if ($user === null) {
            return false;
        }

        app(TenantContext::class)->set($user->tenant);

        if (! Permission::query()->where('name', 'manage communications')->where('guard_name', 'tenant')->exists()) {
            return $user->hasRole('Tenant Owner');
        }

        return $user->hasPermissionTo('manage communications');
    }
}
