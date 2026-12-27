<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrganizationRole;
use App\Enums\PolicyEffect;
use App\Models\Concerns\BelongsToOrganization;
use Carbon\CarbonImmutable;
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
        return $this->attributeMismatch($environment, $time, $ownsResource) === null;
    }

    public function attributeMismatch(?string $environment, DateTimeInterface $time, bool $ownsResource): ?string
    {
        return match (true) {
            $this->environment !== null && $this->environment !== $environment => 'the environment does not match',
            $this->starts_at !== null && $time < $this->starts_at => 'its start time is in the future',
            $this->ends_at !== null && $time >= $this->ends_at => 'its end time has passed',
            $this->owner_only && ! $ownsResource => 'it requires resource ownership',
            default => null,
        };
    }

    /** @param array<string, mixed> $data */
    public function fillDefinition(array $data): void
    {
        $this->fill([
            'action' => $data['action'],
            'role' => $data['role'],
            'effect' => $data['effect'],
            'environment' => $data['environment'] ?? null,
            'starts_at' => isset($data['starts_at']) ? CarbonImmutable::parse($data['starts_at']) : null,
            'ends_at' => isset($data['ends_at']) ? CarbonImmutable::parse($data['ends_at']) : null,
            'owner_only' => $data['owner_only'] ?? false,
        ]);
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
