<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Membership;
use App\Models\Organization;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

class ResourcePolicy
{
    public function __construct(private OrganizationContext $context) {}

    public function viewAny(User $user, Organization $organization): Response
    {
        return Gate::forUser($user)->inspect('view', $organization);
    }

    public function view(User $user, Resource $resource): Response
    {
        $organizationId = $this->context->id();

        if ($organizationId !== null
            && $organizationId === (int) $resource->organization_id
            && Membership::query()->whereBelongsTo($user)->exists()
        ) {
            return Response::allow();
        }

        return Response::denyAsNotFound();
    }
}
