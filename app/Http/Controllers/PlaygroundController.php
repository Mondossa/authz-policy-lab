<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\EvaluatePolicyAction;
use App\Enums\OrganizationRole;
use App\Http\Requests\EvaluatePolicyRequest;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Resource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PlaygroundController extends Controller
{
    public function index(Request $request): View
    {
        return view('playground', [
            'organizations' => $request->user()->organizations()->orderBy('name')->orderBy('organizations.id')->paginate(15),
        ]);
    }

    public function organization(Request $request, Organization $organization, EvaluatePolicyAction $evaluate): View
    {
        Gate::authorize('view', $organization);

        $actor = $request->user();
        $resources = $organization->resources()->orderBy('name')->orderBy('id')->paginate(15);
        $membership = Membership::query()->whereBelongsTo($actor)->firstOrFail();

        if ($membership->role === OrganizationRole::Viewer) {
            $decisions = $evaluate->forLoadedResources($membership, $resources->getCollection(), ['read', 'write']);

            return view('playground-viewer', compact('organization', 'resources', 'decisions'));
        }

        return view('playground', compact('organization', 'resources'));
    }

    public function resource(Request $request, Organization $organization, Resource $resource, EvaluatePolicyAction $evaluate): View
    {
        Gate::authorize('view', $resource);

        return $this->resourceDashboard($request, $organization, $resource, $evaluate);
    }

    public function evaluate(
        EvaluatePolicyRequest $request,
        Organization $organization,
        Resource $resource,
        EvaluatePolicyAction $evaluate,
    ): View {
        return $this->resourceDashboard($request, $organization, $resource, $evaluate, $request->validated('action'));
    }

    private function resourceDashboard(
        Request $request,
        Organization $organization,
        Resource $resource,
        EvaluatePolicyAction $evaluate,
        ?string $action = null,
    ): View {
        $actor = $request->user();
        $role = Membership::query()->whereBelongsTo($actor)->firstOrFail()->role;
        $actions = ['read', 'write'];
        if ($action !== null && ! in_array($action, $actions, true)) {
            $actions[] = $action;
        }
        $decisions = $evaluate->forResources($actor, [$resource->getKey()], $actions);
        $result = $decisions[$resource->getKey()] ?? [];
        $access = ['read' => $result['read'] ?? false, 'write' => $result['write'] ?? false];
        $allowed = $action === null ? null : ($result[$action] ?? false);

        $view = $role === OrganizationRole::Viewer ? 'playground-viewer-resource' : 'playground';

        return view($view, compact('organization', 'resource', 'role', 'access', 'action', 'allowed'));
    }
}
