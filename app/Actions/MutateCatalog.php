<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\AccessRequest;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\PolicyVersion;
use App\Models\Resource;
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
            AccessRequest::outstanding()->where('resource_id', $resource->id)->update([
                'cancelled_at' => now(), 'cancellation_reason' => 'Resource deleted',
            ]);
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
        if ($policy->exists && ! $resource->versions()->where('policy_id', $policy->id)->exists()) {
            PolicyVersion::record($policy, 'baseline');
        }

        if ($operation === 'policies.destroy') {
            PolicyVersion::record($policy, 'deleted');
            $policy->delete();

            return $policy;
        }

        $policy->fillDefinition($data);
        $policy->organization()->associate($organization);
        $policy->resource()->associate($resource);
        $policy->save();
        PolicyVersion::record($policy, $operation === 'policies.store' ? 'created' : 'updated');

        return $policy;
    }

    /** @return array{status: int, body: null, subject_id: int, policy_change: array<string, mixed>} */
    public function restore(Organization $organization, Resource $resource, PolicyVersion $version, int $expectedVersion): array
    {
        $resource = $organization->resources()->findOrFail($resource->id);
        $source = $resource->versions()->where('change', '!=', 'deleted')->findOrFail($version->id);
        $latest = $resource->versions()->where('policy_id', $source->policy_id)->latest('id')->firstOrFail();
        abort_unless($latest->id === $expectedVersion, 409, 'Policy changed. Preview the version again.');

        $policy = $resource->policies()->find($source->policy_id);
        if ($policy === null) {
            abort_unless($latest->change === 'deleted', 409);
            $policy = new Policy;
            $policy->id = $source->policy_id;
            $policy->organization()->associate($organization);
            $policy->resource()->associate($resource);
        }
        $policy->fillDefinition($source->definition);
        $policy->save();
        $restored = PolicyVersion::record($policy, 'restored', $source->id);

        return [
            'status' => 204, 'body' => null, 'subject_id' => $policy->id,
            'policy_change' => $policy->auditDetails() + ['restored_from' => $source->id, 'version_id' => $restored->id],
        ];
    }

    private function routeId(string $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        return $id;
    }
}
