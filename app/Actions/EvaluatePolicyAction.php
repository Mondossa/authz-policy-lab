<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PolicyEffect;
use App\Models\Membership;
use App\Models\Policy;
use App\Models\Resource;
use App\Models\User;

class EvaluatePolicyAction
{
    public function handle(User $actor, Resource $resource, string $action): bool
    {
        $resourceId = (int) $resource->getKey();

        return $this->forResources($actor, [$resourceId], [$action])[$resourceId][$action] ?? false;
    }

    /**
     * @param  list<int>  $resourceIds
     * @param  list<string>  $actions
     * @return array<int, array<string, bool>>
     */
    public function forResources(User $actor, array $resourceIds, array $actions): array
    {
        if ($resourceIds === [] || $actions === []) {
            return [];
        }

        $membership = Membership::query()->whereBelongsTo($actor)->first();
        if ($membership === null) {
            return [];
        }

        $resources = Resource::query()->whereKey($resourceIds)->get(['id', 'owner_id'])->keyBy('id');
        $environment = app()->environment();
        $time = now();
        $effects = [];

        $policies = Policy::query()
            ->whereIntegerInRaw('resource_id', $resources->keys()->all())
            ->whereIn('action', $actions)
            ->where('role', $membership->role->value)
            ->cursor();

        foreach ($policies as $policy) {
            $resourceId = $policy->resource_id;
            $action = $policy->action;
            $ownsResource = $resources[$resourceId]->owner_id === $actor->getKey();
            if (($effects[$resourceId][$action] ?? null) === PolicyEffect::Deny
                || ! $policy->matchesAttributes($environment, $time, $ownsResource)) {
                continue;
            }

            $effects[$resourceId][$action] = $policy->effect;
        }

        $decisions = [];
        foreach ($resources->keys() as $resourceId) {
            foreach ($actions as $action) {
                $decisions[$resourceId][$action] = ($effects[$resourceId][$action] ?? null) === PolicyEffect::Allow;
            }
        }

        return $decisions;
    }
}
