<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\IdempotentMutation;
use App\Actions\MutateCatalog;
use App\Http\Requests\CatalogMutationRequest;
use App\Http\Resources\PolicyResource;
use App\Http\Resources\ResourceResource;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\User;
use Symfony\Component\HttpFoundation\Response;

class CatalogMutationController extends Controller
{
    public function __invoke(
        CatalogMutationRequest $request,
        Organization $organization,
        IdempotentMutation $mutations,
        MutateCatalog $catalog,
    ): Response {
        /** @var User $user */
        $user = $request->user();
        $resourceId = $request->route('resourceId');
        $policyId = $request->route('policyId');
        $operation = $request->operation();

        return $mutations->handle(
            $organization,
            $user,
            $request->ability(),
            $operation,
            $request->idempotencyKey(),
            $request->payloadFingerprint([$resourceId, $policyId]),
            static function () use ($catalog, $organization, $operation, $resourceId, $policyId, $request): array {
                $record = $catalog->handle($organization, $operation, $resourceId, $policyId, $request->validated());
                $event = [
                    'subject_id' => $record->getKey(),
                    'policy_change' => $record instanceof Policy ? $record->auditDetails() : null,
                ];

                if (str_ends_with($operation, '.destroy')) {
                    return ['status' => 204, 'body' => null] + $event;
                }

                $resource = $record instanceof Policy ? new PolicyResource($record) : new ResourceResource($record);

                return [
                    'status' => str_ends_with($operation, '.store') ? 201 : 200,
                    'body' => ['data' => $resource->resolve($request)],
                ] + $event;
            },
        );
    }
}
