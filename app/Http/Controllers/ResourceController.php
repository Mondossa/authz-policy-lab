<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\ResourceResource;
use App\Models\Organization;
use App\Models\Resource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class ResourceController extends Controller
{
    public function index(Organization $organization): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', [Resource::class, $organization]);

        return ResourceResource::collection($organization->resources()->orderBy('id')->paginate(25));
    }

    public function show(Organization $organization, Resource $resource): ResourceResource
    {
        Gate::authorize('view', $resource);

        return new ResourceResource($resource);
    }
}
