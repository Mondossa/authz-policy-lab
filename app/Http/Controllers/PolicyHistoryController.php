<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\IdempotentMutation;
use App\Actions\MutateCatalog;
use App\Actions\PreviewPolicyImpact;
use App\Http\Requests\PlaygroundMutationRequest;
use App\Models\Organization;
use App\Models\PolicyVersion;
use App\Models\Resource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class PolicyHistoryController extends Controller
{
    public function index(Organization $organization, Resource $resource): View
    {
        Gate::authorize('restorePolicy', $organization);

        return view('playground-policy-history', [
            'organization' => $organization,
            'resource' => $resource,
            'versions' => $resource->versions()->latest('id')->paginate(20),
        ]);
    }

    public function preview(Organization $organization, Resource $resource, PolicyVersion $version, PreviewPolicyImpact $preview): Response
    {
        Gate::authorize('restorePolicy', $organization);
        abort_if($version->change === 'deleted', 404);
        $latest = $resource->versions()->where('policy_id', $version->policy_id)->max('id');
        $policy = $resource->policies()->find($version->policy_id);
        $proposal = $version->proposal();

        return response()->view('playground-policy-preview', [
            'organization' => $organization,
            'resource' => $resource,
            'version' => $version,
            'policy' => $policy,
            'proposal' => $proposal,
            'comparison' => $preview->handle($resource, $policy, $proposal),
            'fields' => ['expected_version' => $latest],
            'publishUrl' => route('playground.policies.restore', [$organization, $resource, $version]),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function restore(PlaygroundMutationRequest $request, Organization $organization, Resource $resource, PolicyVersion $version, IdempotentMutation $mutations, MutateCatalog $catalog): RedirectResponse
    {
        $mutations->handle(
            $organization, $request->user(), 'restorePolicy', 'playground.policies.restore',
            $request->idempotencyKey(),
            $request->payloadFingerprint([(string) $resource->id, (string) $version->id]),
            static fn (): array => $catalog->restore($organization, $resource, $version, (int) $request->validated('expected_version')),
        );

        return to_route('playground.policies.history', [$organization, $resource], 303)
            ->with('policy-status', 'Restored version #'.$version->id.' as a new version.');
    }
}
