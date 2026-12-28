<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\DutyRules;
use App\Actions\IdempotentMutation;
use App\Http\Requests\PlaygroundMutationRequest;
use App\Models\Organization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class DutyRuleController extends Controller
{
    public function __construct(private readonly DutyRules $duties) {}

    public function index(Organization $organization): Response
    {
        Gate::authorize('viewDuties', $organization);

        return response()->view('playground-duties', compact('organization') + $this->duties->dashboard())->header('Cache-Control', 'private, no-store');
    }

    public function preview(PlaygroundMutationRequest $request, Organization $organization): Response
    {
        return response()->view('playground-duties', compact('organization') + $this->duties->preview($request->validated()))->header('Cache-Control', 'private, no-store');
    }

    public function mutate(PlaygroundMutationRequest $request, Organization $organization, IdempotentMutation $mutations): RedirectResponse
    {
        $target = $request->route('rule');
        $mutations->handle($organization, $request->user(), $request->ability(), 'playground.'.$request->operation(), $request->idempotencyKey(), $request->payloadFingerprint([$target]), function () use ($request, $target): array {
            $id = $target === null ? $this->duties->activate($request->validated(), $request->user()->id) : $this->duties->remove((int) $target);

            return ['status' => 204, 'body' => null, 'subject_id' => $id];
        });

        return to_route('playground.duties.index', $organization, 303)->with('duty-status', $target === null ? 'Rule activated.' : 'Rule removed.');
    }
}
