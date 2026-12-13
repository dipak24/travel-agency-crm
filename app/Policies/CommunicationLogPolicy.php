<?php

namespace App\Policies;

use App\Models\CommunicationLog;
use App\Models\TenantUser;
use App\Support\CommunicationAccess;

/**
 * The email log is a record: it can be read and failed emails resent, never edited or deleted.
 */
class CommunicationLogPolicy
{
    public function viewAny(TenantUser $user): bool
    {
        return CommunicationAccess::allows($user);
    }

    public function view(TenantUser $user, CommunicationLog $log): bool
    {
        return $user->tenant_id === $log->tenant_id && CommunicationAccess::allows($user);
    }

    public function resend(TenantUser $user, CommunicationLog $log): bool
    {
        return $this->view($user, $log);
    }

    public function create(TenantUser $user): bool
    {
        return false;
    }

    public function update(TenantUser $user, CommunicationLog $log): bool
    {
        return false;
    }

    public function delete(TenantUser $user, CommunicationLog $log): bool
    {
        return false;
    }

    public function deleteAny(TenantUser $user): bool
    {
        return false;
    }
}
