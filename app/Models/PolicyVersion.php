<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class PolicyVersion extends Model
{
    use BelongsToOrganization;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['definition' => 'array'];
    }

    public static function record(Policy $policy, string $change, ?int $source = null): self
    {
        $version = new self;
        $version->forceFill([
            'organization_id' => $policy->organization_id,
            'resource_id' => $policy->resource_id,
            'policy_id' => $policy->getKey(),
            'change' => $change,
            'restored_from' => $source,
            'definition' => $policy->only(['action', 'role', 'effect', 'environment', 'starts_at', 'ends_at', 'owner_only']),
        ])->save();

        return $version;
    }

    public function proposal(): Policy
    {
        $policy = new Policy;
        $policy->fillDefinition($this->definition);

        return $policy;
    }
}
