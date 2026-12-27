<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PolicyEffect;
use App\Models\Membership;
use App\Models\Policy;
use App\Models\Resource;
use App\Models\User;
use DateTimeInterface;

class EvaluatePolicyAction
{
    public function handle(User $actor, Resource $resource, string $action): bool
    {
        return $this->forSubject((int) $actor->getKey(), $resource, $action);
    }

    public function forSubject(int $subjectId, Resource $resource, string $action): bool
    {
        $resourceId = (int) $resource->getKey();

        return $this->evaluateResources($subjectId, [$resourceId], [$action])[$resourceId][$action] ?? false;
    }

    /**
     * @param  list<int>  $resourceIds
     * @param  list<string>  $actions
     * @return array<int, array<string, bool>>
     */
    public function forResources(User $actor, array $resourceIds, array $actions): array
    {
        return $this->evaluateResources((int) $actor->getKey(), $resourceIds, $actions);
    }

    /**
     * @param  list<int>  $resourceIds
     * @param  list<string>  $actions
     * @return array<int, array<string, bool>>
     */
    private function evaluateResources(int $subjectId, array $resourceIds, array $actions): array
    {
        if ($resourceIds === [] || $actions === []) {
            return [];
        }

        $membership = Membership::query()->where('user_id', $subjectId)->first();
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
            $ownsResource = $resources[$resourceId]->owner_id === $subjectId;
            if (! $this->takesPrecedence($policy->effect, $effects[$resourceId][$action] ?? null)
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

    /**
     * @param  iterable<Policy>  $policies  Policies for a single resource, action, and role.
     * @return array{allowed: bool, reason: string}
     */
    public function explain(iterable $policies, string $environment, DateTimeInterface $time, bool $ownsResource): array
    {
        $winner = null;
        $missedGrant = null;

        foreach ($policies as $policy) {
            if (! $this->takesPrecedence($policy->effect, $winner?->effect)) {
                continue;
            }

            $mismatch = $policy->attributeMismatch($environment, $time, $ownsResource);
            if ($mismatch === null) {
                $winner = $policy;
            } elseif ($policy->effect === PolicyEffect::Allow) {
                $missedGrant ??= $mismatch;
            }
        }

        if ($winner === null) {
            return [
                'allowed' => false,
                'reason' => $missedGrant === null
                    ? 'No policy grants this access.'
                    : 'No grant matches. An allow rule did not apply because '.$missedGrant.'.',
            ];
        }

        $label = $winner->exists ? 'Policy #'.$winner->getKey() : 'The proposed policy';

        return $winner->effect === PolicyEffect::Allow
            ? ['allowed' => true, 'reason' => $label.' grants this access.']
            : ['allowed' => false, 'reason' => $label.' explicitly denies access and takes precedence over any grant.'];
    }

    private function takesPrecedence(PolicyEffect $candidate, ?PolicyEffect $current): bool
    {
        return $current === null || ($candidate === PolicyEffect::Deny && $current === PolicyEffect::Allow);
    }
}
