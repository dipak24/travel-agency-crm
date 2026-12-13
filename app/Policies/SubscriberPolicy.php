<?php

namespace App\Policies;

use App\Models\Subscriber;
use App\Models\TenantUser;
use App\Support\CommunicationAccess;

/**
 * Subscribers are deactivated, never deleted, so their subscription history is kept.
 */
class SubscriberPolicy
{
    public function viewAny(TenantUser $user): bool
    {
        return CommunicationAccess::allows($user);
    }

    public function view(TenantUser $user, Subscriber $subscriber): bool
    {
        return $user->tenant_id === $subscriber->tenant_id && CommunicationAccess::allows($user);
    }

    public function create(TenantUser $user): bool
    {
        return CommunicationAccess::allows($user);
    }

    public function update(TenantUser $user, Subscriber $subscriber): bool
    {
        return $this->view($user, $subscriber);
    }

    public function delete(TenantUser $user, Subscriber $subscriber): bool
    {
        return false;
    }

    public function deleteAny(TenantUser $user): bool
    {
        return false;
    }
}
