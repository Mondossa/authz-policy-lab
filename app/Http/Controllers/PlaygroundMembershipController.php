<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\IdempotentMutation;
use App\Actions\MutateMembership;
use App\Enums\OrganizationRole;
use App\Http\Requests\PlaygroundMutationRequest;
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
            'roles' => OrganizationRole::cases(),
        ]);
    }

    public function mutate(
        PlaygroundMutationRequest $request,
        Organization $organization,
        IdempotentMutation $mutations,
        MutateMembership $memberships,
    ): RedirectResponse {
        $operation = $request->operation();
        $membershipId = $request->route('membershipId');
        $mutations->handle(
            $organization,
            $request->user(),
            $request->ability(),
            'playground.'.$operation,
            $request->idempotencyKey(),
            $request->payloadFingerprint([$membershipId]),
            static function () use ($request, $organization, $operation, $membershipId, $memberships): array {
                $membership = $memberships->handle($organization, $operation, $membershipId, $request->validated());

                return ['status' => 204, 'body' => null, 'subject_id' => $membership->getKey()];
            },
        );

        $message = match ($operation) {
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
