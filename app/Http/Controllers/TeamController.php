<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\IdempotentMutation;
use App\Actions\ManageTeams;
use App\Http\Requests\PlaygroundMutationRequest;
use App\Models\Organization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class TeamController extends Controller
{
    public function __construct(private readonly ManageTeams $teams) {}

    public function index(Request $request, Organization $organization, ?int $team = null): Response
    {
        $customRoles = $request->routeIs('playground.roles.*');
        Gate::authorize($customRoles ? 'manageMemberships' : 'manageCatalog', $organization);

        return response()->view('playground-teams', compact('organization', 'customRoles') + $this->teams->dashboard($team, $customRoles))->header('Cache-Control', 'private, no-store');
    }

    public function mutate(PlaygroundMutationRequest $request, Organization $organization, IdempotentMutation $mutations): RedirectResponse
    {
        $team = $request->route('team');
        $entry = $request->route('entry');
        $operation = $request->operation();
        $response = $mutations->handle($organization, $request->user(), $request->ability(), 'playground.'.$operation, $request->idempotencyKey(), $request->payloadFingerprint([$team, $entry]), function () use ($operation, $request, $team, $entry): array {
            $id = $this->teams->handle($operation, $team === null ? null : (int) $team, $entry === null ? null : (int) $entry, $request->validated());

            return ['status' => 200, 'body' => ['id' => $id], 'subject_id' => $id];
        });
        [$category,$command] = explode('.', $operation, 2);
        $target = $command === 'store' ? $response->getData()->id : $team;

        return ($command === 'destroy' ? to_route('playground.'.$category.'.index', $organization, 303) : to_route('playground.'.$category.'.show', [$organization, $target], 303))->with('team-status', match ($operation) {
            'roles.store' => 'Custom role created.','roles.destroy' => 'Custom role deleted.','roles.join' => 'Role assigned.','roles.leave' => 'Role removed.','roles.grant' => 'Permission assigned to role.','roles.revoke' => 'Permission revoked from role.',
            'teams.store' => 'Team created.','teams.destroy' => 'Team deleted.','teams.join' => 'Person added.','teams.leave' => 'Person removed.','teams.grant' => 'Permission assigned.','teams.revoke' => 'Team permission revoked.',
        });
    }
}
