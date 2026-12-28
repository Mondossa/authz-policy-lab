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
use Illuminate\Support\Facades\DB;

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

        return $this->forLoadedResources($membership, $resources, $actions);
    }

    /**
     * @param  Collection<int, resource>  $resources
     * @param  list<string>  $actions
     * @return array<int, array<string, bool>>
     */
    public function forLoadedResources(Membership $membership, Collection $resources, array $actions): array
    {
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
     * @return array<int, array<int, array<string, array{allowed:bool, teams:list<array{id:int,name:string,grant_id:int}>, custom_roles:list<array{id:int,name:string,grant_id:int}>, duty_conflicts:list<int>, effect:?PolicyEffect, temporary:bool, grant_id:?int, expires_at:?DateTimeInterface, rules:list<array{policy:Policy, mismatch:?string}>}>>>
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
        $requested = $actions;
        $duties = DB::table('duty_rules')->where('organization_id', $organizationId)->whereIntegerInRaw('resource_id', $resourceIds)
            ->where(function ($query) use ($requested): void {
                $query->whereIn('first_action', $requested)->orWhereIn('second_action', $requested);
            })->get();
        foreach ($duties as $rule) {
            $actions[] = $rule->first_action;
            $actions[] = $rule->second_action;
        }
        $actions = array_values(array_unique($actions));
        $roles = $members->map(fn (Membership $member): string => $member->role->value)->unique()->all();
        $policies = Policy::query()->whereIntegerInRaw('resource_id', $resourceIds)
            ->whereIn('action', $actions)->whereIn('role', $roles)->orderBy('id');
        $excluded = [];
        $exceptions = DB::table('review_exclusions')->where('organization_id', $organizationId)
            ->whereIntegerInRaw('membership_id', $members->modelKeys())->whereIn('action', $actions);
        if (! $details && $members->count() === 1) {
            $policies->where(function ($query) use ($exceptions): void {
                $query->where('effect', PolicyEffect::Deny->value)->orWhereNotExists(
                    $exceptions->whereColumn('policy_id', 'policies.id')->whereColumn('role', 'policies.role')->whereColumn('action', 'policies.action')
                );
            });
        } else {
            foreach ($exceptions->get() as $exception) {
                $excluded[$exception->membership_id][$exception->role][$exception->action][$exception->policy_id] = true;
            }
        }

        // Each role has at most two policy outcomes per resource: owner and non-owner.
        $outcomes = [];
        foreach ($policies->cursor() as $policy) {
            foreach ([0, 1] as $owns) {
                $outcome = &$outcomes[$policy->resource_id][$policy->role->value][$policy->action][$owns];
                $mismatch = $policy->attributeMismatch($environment, $time, (bool) $owns);
                if ($mismatch === null && $this->takesPrecedence($policy->effect, $outcome['effect'] ?? null)) {
                    $outcome['effect'] = $policy->effect;
                }
                if ($details || $excluded !== []) {
                    $outcome['rules'][] = ['policy' => $policy, 'mismatch' => $mismatch];
                }
                unset($outcome);
            }
        }

        $inherited = [];
        $teamGrants = DB::table('team_grants as g')
            ->join('teams as t', 't.id', '=', 'g.team_id')
            ->join('team_members as m', 'm.team_id', '=', 'g.team_id')
            ->where('g.organization_id', $organizationId)->where('m.organization_id', $organizationId)->where('t.organization_id', $organizationId)
            ->whereIntegerInRaw('m.membership_id', $members->modelKeys())
            ->whereIntegerInRaw('g.resource_id', $resourceIds)->whereIn('g.action', $actions)
            ->whereNotExists(function ($query) use ($organizationId): void {
                $query->selectRaw('1')->from('review_team_exclusions')->where('organization_id', $organizationId)
                    ->whereColumn('membership_id', 'm.membership_id')->whereColumn('team_grant_id', 'g.id');
            })->orderBy('g.id')->get(['m.membership_id', 'g.resource_id', 'g.action', 'g.id', 'g.team_id', 't.name', 't.kind']);
        foreach ($teamGrants as $source) {
            $inherited[$source->kind][$source->membership_id][$source->resource_id][$source->action][] = ['id' => $source->team_id, 'name' => $source->name, 'grant_id' => $source->id];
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
                ->selectRaw('max(expires_at) as expires_at, max(id) as grant_id')
                ->groupBy('membership_id', 'user_id', 'resource_id', 'action')
                ->get();

            foreach ($grants as $grant) {
                $expiries[$grant->membership_id][$grant->user_id][$grant->resource_id][$grant->action] = $grant;
            }
        }

        $rows = [];
        foreach ($members as $member) {
            foreach ($resources as $resource) {
                $owns = (int) ($resource->owner_id === $member->user_id);
                foreach ($actions as $action) {
                    $role = $outcomes[$resource->id][$member->role->value][$action][$owns] ?? [];
                    $effect = $role['effect'] ?? null;
                    $exceptionsForAction = $excluded[$member->id][$member->role->value][$action] ?? [];
                    if ($exceptionsForAction && $effect === PolicyEffect::Allow) {
                        $effect = null;
                        foreach ($role['rules'] as $index => $rule) {
                            if ($rule['mismatch'] !== null) {
                                continue;
                            }
                            if (isset($exceptionsForAction[$rule['policy']->id])) {
                                $role['rules'][$index]['mismatch'] = 'this grant was revoked in an access review';
                            } else {
                                $effect = PolicyEffect::Allow;
                            }
                        }
                    }
                    $grant = $expiries[$member->id][$member->user_id][$resource->id][$action] ?? null;
                    $expiry = $grant?->expires_at;
                    $customRoles = $inherited['custom_role'][$member->id][$resource->id][$action] ?? [];
                    $teams = $inherited['team'][$member->id][$resource->id][$action] ?? [];
                    $temporary = $expiry !== null && $time < $expiry;
                    $rows[$member->id][$resource->id][$action] = [
                        'duty_conflicts' => [],
                        'allowed' => $effect === PolicyEffect::Allow || ($effect === null && ($temporary || $teams !== [] || $customRoles !== [])),
                        'teams' => $teams, 'custom_roles' => $customRoles,
                        'effect' => $effect,
                        'temporary' => $temporary,
                        'grant_id' => $grant?->grant_id,
                        'expires_at' => $expiry,
                        'rules' => $role['rules'] ?? [],
                    ];
                }
            }
        }

        if ($duties->isNotEmpty()) {
            foreach ($members as $member) {
                foreach ($duties as $rule) {
                    $cells = $rows[$member->id][$rule->resource_id];
                    if ($cells[$rule->first_action]['allowed'] && $cells[$rule->second_action]['allowed']) {
                        foreach ([$rule->first_action, $rule->second_action] as $action) {
                            $rows[$member->id][$rule->resource_id][$action]['duty_conflicts'][] = $rule->id;
                        }
                    }
                }
                foreach ($resources as $resource) {
                    foreach ($actions as $action) {
                        if (! in_array($action, $requested, true)) {
                            unset($rows[$member->id][$resource->id][$action]);
                        } elseif ($rows[$member->id][$resource->id][$action]['duty_conflicts']) {
                            $rows[$member->id][$resource->id][$action]['allowed'] = false;
                        }
                    }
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
