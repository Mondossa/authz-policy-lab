<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrganizationRole;
use App\Enums\PolicyEffect;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\PolicyFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['action', 'role', 'effect', 'environment', 'starts_at', 'ends_at', 'owner_only'])]
class Policy extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<PolicyFactory> */
    use HasFactory;

    /** @return BelongsTo<resource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }

    public function matchesAttributes(?string $environment, DateTimeInterface $time, bool $ownsResource): bool
    {
        return ($this->environment === null || $this->environment === $environment)
            && ($this->starts_at === null || $time >= $this->starts_at)
            && ($this->ends_at === null || $time < $this->ends_at)
            && (! $this->owner_only || $ownsResource);
    }

    /** @return array{action: string, conditional: bool, effect: string, resource_id: int, role: string} */
    public function auditDetails(): array
    {
        return [
            'action' => $this->action,
            'conditional' => $this->environment !== null || $this->starts_at !== null || $this->ends_at !== null || $this->owner_only,
            'effect' => $this->effect->value,
            'resource_id' => (int) $this->resource_id,
            'role' => $this->role->value,
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'role' => OrganizationRole::class,
            'effect' => PolicyEffect::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'owner_only' => 'boolean',
        ];
    }
}
