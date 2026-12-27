<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\OrganizationRole;
use App\Models\AccessRequest;
use App\Models\Membership;
use App\Models\Resource;
use App\Tenancy\OrganizationContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AccessRequest> */
class AccessRequestFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        $organizationId = app(OrganizationContext::class)->id();

        return [
            'organization_id' => $organizationId,
            'membership_id' => Membership::factory()->state(['organization_id' => $organizationId, 'role' => OrganizationRole::Member]),
            'user_id' => static fn (array $attributes): int => Membership::query()->findOrFail($attributes['membership_id'])->user_id,
            'resource_id' => Resource::factory()->state(['organization_id' => $organizationId]),
            'resource_name' => static fn (array $attributes): string => Resource::query()->findOrFail($attributes['resource_id'])->name,
            'action' => 'write',
            'hours' => 24,
            'justification' => fake()->sentence(),
        ];
    }
}
