<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Resource;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

class PolicyPolicy
{
    public function viewAny(User $user, Resource $resource): Response
    {
        $visibility = Gate::forUser($user)->inspect('view', $resource);

        if ($visibility->denied()) {
            return $visibility;
        }

        return Membership::query()
            ->whereBelongsTo($user)
            ->whereIn('role', [OrganizationRole::OrgOwner->value, OrganizationRole::OrgAdmin->value])
            ->exists()
                ? Response::allow()
                : Response::deny();
    }
}
