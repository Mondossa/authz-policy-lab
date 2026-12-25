<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Membership;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class MutateCatalog
{
    /** @param array<string, mixed> $data */
    public function handle(
        Organization $organization,
        string $operation,
        ?string $resourceId,
        ?string $policyId,
        array $data,
    ): Resource|Policy {
        $resource = $resourceId === null
            ? new Resource(['name' => $data['name']])
            : $organization->resources()->findOrFail($this->routeId($resourceId));

        if (str_starts_with($operation, 'policies.')) {
            $policy = $policyId === null
                ? new Policy
                : $resource->policies()->findOrFail($this->routeId($policyId));

            return $this->mutatePolicy($organization, $resource, $policy, $operation, $data);
        }

        if ($operation === 'resources.destroy') {
            $resource->delete();

            return $resource;
        }

        $owner = isset($data['owner_id'])
            ? Membership::query()->where('user_id', $data['owner_id'])->first()
            : null;

        if (isset($data['owner_id']) && $owner === null) {
            throw ValidationException::withMessages(['owner_id' => 'The owner must be a member of this organization.']);
        }

        $resource->name = $data['name'];
        $resource->owner()->associate($owner?->user_id);
        $resource->organization()->associate($organization);
        $resource->save();

        return $resource;
    }

    /** @param array<string, mixed> $data */
    private function mutatePolicy(Organization $organization, Resource $resource, Policy $policy, string $operation, array $data): Policy
    {
        if ($operation === 'policies.destroy') {
            $policy->delete();

            return $policy;
        }

        $policy->fill([
            'action' => $data['action'],
            'role' => $data['role'],
            'effect' => $data['effect'],
            'environment' => $data['environment'] ?? null,
            'starts_at' => isset($data['starts_at']) ? CarbonImmutable::parse($data['starts_at']) : null,
            'ends_at' => isset($data['ends_at']) ? CarbonImmutable::parse($data['ends_at']) : null,
            'owner_only' => $data['owner_only'] ?? false,
        ]);
        $policy->organization()->associate($organization);
        $policy->resource()->associate($resource);
        $policy->save();

        return $policy;
    }

    private function routeId(string $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        return $id;
    }
}
