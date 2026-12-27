<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\EvaluatePolicyAction;
use App\Http\Requests\ApplicationAuthorizationRequest;
use App\Models\Organization;
use App\Models\Resource;
use Illuminate\Http\JsonResponse;

class ApplicationAuthorizationController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(
        ApplicationAuthorizationRequest $request,
        Organization $organization,
        Resource $resource,
        EvaluatePolicyAction $evaluatePolicy,
    ): JsonResponse {
        $allowed = $evaluatePolicy->forSubject((int) $request->validated('subject_id'), $resource, $request->validated('action'));

        return response()->json(['data' => ['allowed' => $allowed]])->header('Cache-Control', 'no-store, private');
    }
}
