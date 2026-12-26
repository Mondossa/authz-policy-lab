<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\IdempotentMutation;
use App\Actions\MutateCatalog;
use App\Http\Requests\PlaygroundMutationRequest;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class PlaygroundCatalogController extends Controller
{
    public function index(Organization $organization): View
    {
        Gate::authorize('manageCatalog', $organization);

        return view('playground-catalog', [
            'organization' => $organization,
            'resources' => $organization->resources()->orderBy('name')->orderBy('id')->paginate(15),
            'owners' => $this->ownerOptions(),
        ]);
    }

    public function edit(Organization $organization, Resource $resource): View
    {
        Gate::authorize('manageCatalog', $organization);

        return view('playground-catalog', [
            'organization' => $organization,
            'resource' => $resource,
            'owners' => $this->ownerOptions(),
        ]);
    }

    public function mutate(
        PlaygroundMutationRequest $request,
        Organization $organization,
        IdempotentMutation $mutations,
        MutateCatalog $catalog,
    ): RedirectResponse {
        $operation = $request->operation();
        $resourceId = $request->route('resourceId');
        $policyId = $request->route('policyId');

        $mutations->handle(
            $organization,
            $request->user(),
            $request->ability(),
            'playground.'.$operation,
            $request->idempotencyKey(),
            $request->payloadFingerprint([$resourceId, $policyId]),
            static function () use ($catalog, $organization, $operation, $resourceId, $policyId, $request): array {
                $record = $catalog->handle($organization, $operation, $resourceId, $policyId, $request->safe()->except('idempotency_key'));

                return [
                    'status' => 204,
                    'body' => null,
                    'subject_id' => $record->getKey(),
                    'policy_change' => $record instanceof Policy ? $record->auditDetails() : null,
                ];
            },
        );

        if (str_starts_with($operation, 'policies.')) {
            return to_route('playground.policies.index', [$organization, $resourceId], 303)
                ->with('policy-status', $operation === 'policies.destroy' ? 'Policy deleted.' : 'Policy saved.');
        }

        return to_route('playground.resources.index', $organization, 303)
            ->with('catalog-status', $operation === 'resources.destroy' ? 'Resource deleted.' : 'Resource saved.');
    }

    /** @return array<int, string> */
    private function ownerOptions(): array
    {
        return Membership::query()
            ->join('users', 'users.id', '=', 'memberships.user_id')
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->pluck('users.name', 'users.id')
            ->all();
    }
}
