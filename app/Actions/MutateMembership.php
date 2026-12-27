<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganizationRole;
use App\Models\AccessRequest;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class MutateMembership
{
    /** @param array<string, mixed> $fields */
    public function handle(Organization $organization, string $operation, ?string $membershipId, array $fields): Membership
    {
        if ($operation === 'memberships.store') {
            $user = User::query()->where('email', $fields['email'])->first(['id']);
            if ($user === null) {
                throw ValidationException::withMessages(['email' => 'Enter the email of an existing account.']);
            }

            if (Membership::query()->whereBelongsTo($user)->exists()) {
                throw ValidationException::withMessages(['email' => 'This account is already a member. Change its role in the member list.']);
            }

            $membership = new Membership(['role' => OrganizationRole::from($fields['role'])]);
            $membership->organization()->associate($organization);
            $membership->user()->associate($user);
            $membership->save();
            Invitation::query()->where('email', strtolower($fields['email']))->delete();

            return $membership;
        }

        $id = filter_var($membershipId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        $membership = Membership::query()->findOrFail($id);
        $newRole = $operation === 'memberships.update' ? OrganizationRole::from($fields['role']) : null;

        if ($membership->role === OrganizationRole::OrgOwner && $newRole !== OrganizationRole::OrgOwner
            && ! Membership::query()->where('role', OrganizationRole::OrgOwner->value)->whereKeyNot($id)->exists()
        ) {
            throw ValidationException::withMessages([
                'owner' => 'This organization needs at least one owner. Assign another owner before changing or revoking this membership.',
            ]);
        }

        if ($newRole !== $membership->role) {
            AccessRequest::outstanding()->where('membership_id', $membership->id)->update([
                'cancelled_at' => now(),
                'cancellation_reason' => $newRole === null ? 'Membership revoked' : 'Role changed',
            ]);
        }

        if ($newRole === null) {
            $membership->delete();
        } else {
            $membership->update(['role' => $newRole]);
        }

        return $membership;
    }
}
