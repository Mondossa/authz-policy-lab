<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\EvaluatePolicyAction;
use App\Http\Requests\EvaluatePolicyRequest;
use App\Models\Organization;
use App\Models\Resource;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class EvaluatePolicyController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(
        EvaluatePolicyRequest $request,
        Organization $organization,
        Resource $resource,
        EvaluatePolicyAction $evaluatePolicy,
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        return response()->json([
            'data' => ['allowed' => $evaluatePolicy->handle($actor, $resource, $request->validated('action'))],
        ]);
    }
}
