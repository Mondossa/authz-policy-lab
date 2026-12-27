<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\PreviewPolicyImpact;
use App\Enums\OrganizationRole;
use App\Enums\PolicyEffect;
use App\Http\Requests\PreviewPolicyRequest;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class PlaygroundPolicyController extends Controller
{
    public function index(Organization $organization, Resource $resource): View
    {
        Gate::authorize('manageCatalog', $organization);

        return view('playground-policies', [
            'organization' => $organization,
            'resource' => $resource,
            'policies' => $resource->policies()->orderBy('id')->paginate(15),
            'roles' => OrganizationRole::cases(),
            'effects' => PolicyEffect::cases(),
        ]);
    }

    public function preview(
        PreviewPolicyRequest $request,
        PreviewPolicyImpact $preview,
        Organization $organization,
        Resource $resource,
        ?Policy $policy = null,
    ): Response {
        $fields = $request->validated();
        $proposal = null;
        if ($request->operation() !== 'policies.destroy') {
            $proposal = new Policy;
            $proposal->fillDefinition($fields);
        }

        return response()->view('playground-policy-preview', [
            'organization' => $organization,
            'resource' => $resource,
            'policy' => $policy,
            'proposal' => $proposal,
            'fields' => $fields,
            'comparison' => $preview->handle($resource, $policy, $proposal),
            'publishUrl' => route('playground.'.$request->operation(), array_filter([$organization, $resource, $policy])),
        ])->header('Cache-Control', 'no-store, private');
    }
}
