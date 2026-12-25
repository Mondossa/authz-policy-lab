<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PolicyEffect;
use App\Models\Membership;
use App\Models\Resource;
use App\Models\User;

class EvaluatePolicyAction
{
    public function handle(User $actor, Resource $resource, string $action): bool
    {
        $membership = Membership::query()->whereBelongsTo($actor)->first();
        $storedResource = Resource::query()->find($resource->getKey());

        if ($membership === null || $storedResource === null) {
            return false;
        }

        $environment = app()->environment();
        $time = now();
        $ownsResource = $storedResource->owner_id === $actor->getKey();
        $allowed = false;

        $policies = $storedResource->policies()
            ->where('action', $action)
            ->where('role', $membership->role->value)
            ->cursor();

        foreach ($policies as $policy) {
            if (! $policy->matchesAttributes($environment, $time, $ownsResource)) {
                continue;
            }

            if ($policy->effect === PolicyEffect::Deny) {
                return false;
            }

            $allowed = true;
        }

        return $allowed;
    }
}
