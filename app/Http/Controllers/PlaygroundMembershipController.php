<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\IdempotentMutation;
use App\Actions\ManageInvitation;
use App\Actions\MutateMembership;
use App\Enums\OrganizationRole;
use App\Http\Requests\PlaygroundMutationRequest;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class PlaygroundMembershipController extends Controller
{
    public function index(Organization $organization): View
    {
        Gate::authorize('manageMemberships', $organization);

        return view('playground-memberships', [
            'organization' => $organization,
            'memberships' => Membership::query()->with('user:id,name,email')->orderBy('id')->paginate(15),
            'invitations' => Invitation::query()->where('expires_at', '>', now())->latest('id')->paginate(10, ['*'], 'invitations'),
            'roles' => OrganizationRole::cases(),
        ]);
    }

    public function mutate(
        PlaygroundMutationRequest $request,
        Organization $organization,
        IdempotentMutation $mutations,
        MutateMembership $memberships,
        ManageInvitation $invitations,
    ): RedirectResponse {
        $operation = $request->operation();
        $targetId = $request->route('membershipId') ?? $request->route('invitationId');
        $mutations->handle(
            $organization,
            $request->user(),
            $request->ability(),
            'playground.'.$operation,
            $request->idempotencyKey(),
            $request->payloadFingerprint([$targetId]),
            static function () use ($request, $organization, $operation, $targetId, $memberships, $invitations): array {
                $subject = match ($operation) {
                    'memberships.invite' => $invitations->invite($organization, $request->validated()),
                    'memberships.revokeInvitation' => $invitations->revoke($targetId),
                    default => $memberships->handle($organization, $operation, $targetId, $request->validated()),
                };

                return ['status' => 204, 'body' => null, 'subject_id' => $subject->getKey()];
            },
        );

        $message = match ($operation) {
            'memberships.invite' => 'Invitation queued for delivery.',
            'memberships.revokeInvitation' => 'Invitation revoked.',
            'memberships.store' => 'Member added.',
            'memberships.update' => 'Role updated.',
            'memberships.destroy' => 'Access revoked.',
        };

        if (Gate::denies('manageMemberships', $organization)) {
            return to_route('playground.index', status: 303)->with('membership-status', $message);
        }

        return to_route('playground.memberships.index', $organization, 303)->with('membership-status', $message);
    }
}
