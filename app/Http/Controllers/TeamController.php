<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\IdempotentMutation;
use App\Actions\ManageTeams;
use App\Http\Requests\PlaygroundMutationRequest;
use App\Models\Organization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class TeamController extends Controller
{
    public function __construct(private readonly ManageTeams $teams) {}

    public function index(Organization $organization, ?int $team = null): Response
    {
        Gate::authorize('manageCatalog', $organization);

        return response()->view('playground-teams', compact('organization') + $this->teams->dashboard($team))->header('Cache-Control', 'private, no-store');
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
        $target = $operation === 'teams.store' ? $response->getData()->id : $team;

        return ($operation === 'teams.destroy' ? to_route('playground.teams.index', $organization, 303) : to_route('playground.teams.show', [$organization, $target], 303))->with('team-status', match ($operation) {
            'teams.store' => 'Team created.','teams.destroy' => 'Team deleted.','teams.join' => 'Person added.','teams.leave' => 'Person removed.','teams.grant' => 'Permission assigned.','teams.revoke' => 'Team permission revoked.',
        });
    }
}
