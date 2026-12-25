<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Organization;
use Illuminate\Http\JsonResponse;

class ShowOrganizationController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Organization $organization): JsonResponse
    {
        return response()->json([
            'data' => [
                'id' => $organization->getKey(),
                'name' => $organization->name,
            ],
        ]);
    }
}
