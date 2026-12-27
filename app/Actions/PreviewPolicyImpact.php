<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Policy;
use App\Models\Resource;
use App\Tenancy\OrganizationContext;

class PreviewPolicyImpact
{
    public function __construct(private readonly EvaluatePolicyAction $evaluator, private readonly OrganizationContext $context) {}

    /**
     * @return array{environment: string, evaluated_at: string, actions: array<string, list<array{role: OrganizationRole, owns_resource: bool, current: array{allowed: bool, reason: string}, proposed: array{allowed: bool, reason: string}}>>}
     */
    public function handle(Resource $resource, ?Policy $current, ?Policy $proposal): array
    {
        $organizationId = $this->context->id();
        abort_unless($organizationId !== null && $organizationId === $resource->organization_id, 404);
        abort_if($current !== null && ($current->organization_id !== $resource->organization_id || $current->resource_id !== $resource->getKey()), 404);

        $actions = array_unique(array_filter([$current?->action, $proposal?->action]));
        $policies = $resource->policies()->whereIn('action', $actions)->orderBy('id')->get();
        $proposedPolicies = $policies->reject(fn (Policy $policy): bool => $policy->is($current));
        if ($proposal !== null) {
            $proposedPolicies->push($proposal);
        }

        $subjects = [];
        foreach (OrganizationRole::cases() as $role) {
            $subjects[] = ['role' => $role, 'owns_resource' => false];
        }

        if ($resource->owner_id !== null) {
            $owner = Membership::query()->where('user_id', $resource->owner_id)->first();
            if ($owner !== null) {
                $subjects[] = ['role' => $owner->role, 'owns_resource' => true];
            }
        }

        $environment = app()->environment();
        $time = now();
        $comparisons = [];
        foreach ($actions as $action) {
            foreach ($subjects as $subject) {
                $matches = fn (Policy $policy): bool => $policy->action === $action && $policy->role === $subject['role'];
                $comparisons[$action][] = $subject + [
                    'current' => $this->evaluator->explain($policies->filter($matches), $environment, $time, $subject['owns_resource']),
                    'proposed' => $this->evaluator->explain($proposedPolicies->filter($matches), $environment, $time, $subject['owns_resource']),
                ];
            }
        }

        return ['environment' => $environment, 'evaluated_at' => $time->utc()->format('Y-m-d H:i:s').' UTC', 'actions' => $comparisons];
    }
}
