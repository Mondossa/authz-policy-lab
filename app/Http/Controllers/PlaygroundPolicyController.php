<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\OrganizationRole;
use App\Enums\PolicyEffect;
use App\Models\Organization;
use App\Models\Resource;
use Illuminate\Contracts\View\View;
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
}
