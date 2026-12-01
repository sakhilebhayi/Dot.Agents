<?php

namespace App\Policies;

use App\Models\AgentSession;
use App\Models\User;
use App\Support\OrgRoles;

class AgentSessionPolicy
{
    public function viewAny(User $user): bool
    {
        return auth()->check();
    }

    /**
     * A chat is the person's own conversation with an agent. Only they, and the business's owner or administrators,
     * may open it or write into it; another member of the business may not.
     */
    public function view(User $user, AgentSession $session): bool
    {
        $role = $user->roleInOrganization($session->organization_id);

        if ($role === null) {
            return false;
        }

        return (int) $session->user_id === (int) $user->id || in_array($role, [OrgRoles::OWNER, OrgRoles::ADMIN], true);
    }

    public function create(User $user): bool
    {
        return auth()->check();
    }

    public function update(User $user, AgentSession $session): bool
    {
        return $user->canInOrganization('agents.manage', $session->organization_id);
    }

    public function delete(User $user, AgentSession $session): bool
    {
        return $user->canInOrganization('agents.manage', $session->organization_id);
    }

    public function forceDelete(User $user, AgentSession $session): bool
    {
        return false;
    }
}
