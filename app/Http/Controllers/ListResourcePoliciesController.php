<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\PolicyResource;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class ListResourcePoliciesController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Organization $organization, Resource $resource): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', [Policy::class, $resource]);

        return PolicyResource::collection($resource->policies()->orderBy('id')->paginate(25));
    }
}
