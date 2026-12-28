<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganizationRole;
use App\Enums\PolicyEffect;
use App\Models\AccessRequest;
use App\Models\Membership;
use App\Models\Policy;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;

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

        $resources = Resource::query()->whereKey($resourceIds)->get(['id', 'organization_id', 'owner_id']);
        $rows = $this->forMemberships(new Collection([$membership]), $resources, $actions, now(), false);
        $decisions = [];
        foreach ($rows[$membership->id] ?? [] as $resourceId => $cells) {
            foreach ($cells as $action => $cell) {
                $decisions[$resourceId][$action] = $cell['allowed'];
            }
        }

        return $decisions;
    }

    /**
     * @param  Collection<int, Membership>  $members
     * @param  Collection<int, resource>  $resources
     * @param  list<string>  $actions
     * @return array<int, array<int, array<string, array{allowed:bool, effect:?PolicyEffect, temporary:bool, expires_at:?DateTimeInterface, rules:list<array{policy:Policy, mismatch:?string}>}>>>
     */
    public function forMemberships(Collection $members, Collection $resources, array $actions, DateTimeInterface $time, bool $details = true): array
    {
        if ($members->isEmpty() || $resources->isEmpty() || $actions === []) {
            return [];
        }

        $organizationId = app(OrganizationContext::class)->id();
        abort_unless($organizationId !== null
            && $members->every(fn (Membership $member): bool => $member->organization_id === $organizationId)
            && $resources->every(fn (Resource $resource): bool => $resource->organization_id === $organizationId), 404);

        $environment = app()->environment();
        $resourceIds = $resources->modelKeys();
        $roles = $members->map(fn (Membership $member): string => $member->role->value)->unique()->all();
        $policies = Policy::query()->whereIntegerInRaw('resource_id', $resourceIds)
            ->whereIn('action', $actions)->whereIn('role', $roles)->orderBy('id')->cursor();

        // Each role has at most two policy outcomes per resource: owner and non-owner.
        $outcomes = [];
        foreach ($policies as $policy) {
            foreach ([0, 1] as $owns) {
                $outcome = &$outcomes[$policy->resource_id][$policy->role->value][$policy->action][$owns];
                $mismatch = $policy->attributeMismatch($environment, $time, (bool) $owns);
                if ($mismatch === null && $this->takesPrecedence($policy->effect, $outcome['effect'] ?? null)) {
                    $outcome['effect'] = $policy->effect;
                }
                if ($details) {
                    $outcome['rules'][] = ['policy' => $policy, 'mismatch' => $mismatch];
                }
                unset($outcome);
            }
        }

        $eligible = $members->filter(fn (Membership $member): bool => $member->role === OrganizationRole::Member);
        $expiries = [];
        if ($eligible->isNotEmpty()) {
            $grants = AccessRequest::query()
                ->whereIntegerInRaw('membership_id', $eligible->modelKeys())
                ->whereIntegerInRaw('resource_id', $resourceIds)
                ->whereIn('action', $actions)
                ->where('decision', 'approved')
                ->whereNull('cancelled_at')
                ->where('decided_at', '<=', $time)
                ->when(! $details, fn ($query) => $query->where('expires_at', '>', $time))
                ->select(['membership_id', 'user_id', 'resource_id', 'action'])
                ->selectRaw('max(expires_at) as expires_at')
                ->groupBy('membership_id', 'user_id', 'resource_id', 'action')
                ->get();

            foreach ($grants as $grant) {
                $expiries[$grant->membership_id][$grant->user_id][$grant->resource_id][$grant->action] = $grant->expires_at;
            }
        }

        $rows = [];
        foreach ($members as $member) {
            foreach ($resources as $resource) {
                $owns = (int) ($resource->owner_id === $member->user_id);
                foreach ($actions as $action) {
                    $role = $outcomes[$resource->id][$member->role->value][$action][$owns] ?? [];
                    $effect = $role['effect'] ?? null;
                    $expiry = $expiries[$member->id][$member->user_id][$resource->id][$action] ?? null;
                    $temporary = $expiry !== null && $time < $expiry;
                    $rows[$member->id][$resource->id][$action] = [
                        'allowed' => $effect === PolicyEffect::Allow || ($effect === null && $temporary),
                        'effect' => $effect,
                        'temporary' => $temporary,
                        'expires_at' => $expiry,
                        'rules' => $role['rules'] ?? [],
                    ];
                }
            }
        }

        return $rows;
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

    public function explicitlyDenied(Membership $member, Resource $resource, string $action): bool
    {
        $denials = $resource->policies()->where('action', $action)
            ->where('role', $member->role->value)->where('effect', PolicyEffect::Deny->value)->get();

        return $denials->contains(static fn (Policy $policy): bool => $policy->matchesAttributes(
            app()->environment(), now(), $resource->owner_id === $member->user_id,
        ));
    }

    private function takesPrecedence(PolicyEffect $candidate, ?PolicyEffect $current): bool
    {
        return $current === null || ($candidate === PolicyEffect::Deny && $current === PolicyEffect::Allow);
    }
}
