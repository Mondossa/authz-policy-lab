<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Auth\Access\Response;

class OrganizationPolicy
{
    public function __construct(private OrganizationContext $context) {}

    public function view(User $user, Organization $organization): Response
    {
        if ($this->context->id() === $organization->getKey()
            && Membership::query()->whereBelongsTo($user)->exists()
        ) {
            return Response::allow();
        }

        return Response::denyAsNotFound();
    }

    public function requestAccess(User $user, Organization $organization): Response
    {
        return $this->authorizeRoles($user, $organization, [OrganizationRole::Member->value]);
    }

    public function viewSecurity(User $user, Organization $organization): Response
    {
        return $this->authorizeRoles($user, $organization, [OrganizationRole::OrgOwner->value, OrganizationRole::OrgAdmin->value, OrganizationRole::Auditor->value]);
    }

    public function viewDuties(User $user, Organization $organization): Response
    {
        return $this->authorizeRoles($user, $organization, [OrganizationRole::OrgOwner->value, OrganizationRole::OrgAdmin->value, OrganizationRole::Auditor->value]);
    }

    public function viewCertifications(User $user, Organization $organization): Response
    {
        return $this->authorizeRoles($user, $organization, [OrganizationRole::OrgOwner->value, OrganizationRole::Auditor->value]);
    }

    public function reviewAccess(User $user, Organization $organization): Response
    {
        return $this->authorizeRoles($user, $organization, [OrganizationRole::OrgOwner->value]);
    }

    public function viewAccessRequests(User $user, Organization $organization): Response
    {
        return $this->authorizeRoles($user, $organization, [
            OrganizationRole::Member->value,
            OrganizationRole::OrgOwner->value,
            OrganizationRole::Auditor->value,
        ]);
    }

    public function manageCatalog(User $user, Organization $organization): Response
    {
        return $this->authorizeRoles($user, $organization, [
            OrganizationRole::OrgOwner->value,
            OrganizationRole::OrgAdmin->value,
        ]);
    }

    public function restorePolicy(User $user, Organization $organization): Response
    {
        return $this->authorizeRoles($user, $organization, [OrganizationRole::OrgOwner->value]);
    }

    public function manageMemberships(User $user, Organization $organization): Response
    {
        return $this->authorizeRoles($user, $organization, [OrganizationRole::OrgOwner->value]);
    }

    public function exportAudit(User $user, Organization $organization): Response
    {
        return $this->authorizeRoles($user, $organization, [
            OrganizationRole::OrgOwner->value,
            OrganizationRole::OrgAdmin->value,
            OrganizationRole::Auditor->value,
        ]);
    }

    /** @param list<string> $roles */
    private function authorizeRoles(User $user, Organization $organization, array $roles): Response
    {
        if ($this->context->id() !== $organization->getKey()) {
            return Response::denyAsNotFound();
        }

        $membership = Membership::query()->whereBelongsTo($user)->first();

        if ($membership === null) {
            return Response::denyAsNotFound();
        }

        return in_array($membership->role->value, $roles, true) ? Response::allow() : Response::deny();
    }
}
