<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\IdempotencyKey;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class IdempotentMutation
{
    public function __construct(private readonly OrganizationContext $context, private readonly AuditTrail $audit, private readonly NotificationInbox $inbox) {}

    /**
     * @param  Closure(): array{status: int, body: ?array<string, mixed>, subject_id: int, policy_change?: array{action: string, conditional: bool, effect: string, resource_id: int, role: string}|null}  $mutate
     */
    public function handle(
        Organization $organization,
        User $user,
        string $ability,
        string $operation,
        string $key,
        string $fingerprint,
        Closure $mutate,
    ): Response {
        $organizationId = $organization->getKey();
        abort_unless($this->context->id() === $organizationId, 404);

        $stored = DB::transaction(function () use ($organization, $organizationId, $user, $ability, $operation, $key, $fingerprint, $mutate): IdempotencyKey {
            $concurrentCreates = $operation === 'resources.store' && DB::getDriverName() === 'pgsql';
            $organizations = Organization::query();
            if ($concurrentCreates) {
                $organizations->sharedLock();
            } else {
                $organizations->lockForUpdate();
            }
            $organizations->findOrFail($organizationId);
            $membership = Membership::query()->whereBelongsTo($user)->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize($ability, $organization);
            $keyHash = hash('sha256', $key);

            $existing = IdempotencyKey::query()
                ->where('user_id', $user->getKey())
                ->where('operation', $operation)
                ->where('key_hash', $keyHash)
                ->first();

            if ($existing !== null) {
                abort_if($existing->expires_at->lte(now()), 409, 'The idempotency key has expired and is awaiting cleanup.');
                abort_unless(hash_equals($existing->fingerprint, $fingerprint), 422, 'The idempotency key was used with a different payload or target.');

                return $existing;
            }

            $guard = preg_match('/^(?:playground\.)?(?:(?:teams|roles)\.(?:join|grant)|policies\.|resources\.update|memberships\.(?:store|update)|access\.approve)/', $operation) ? app(DutyRules::class) : null;
            $time = now();
            $before = $guard?->conflicts($time);
            $result = $mutate();
            $guard?->rejectNew($before, $time);
            $stored = new IdempotencyKey;
            $stored->forceFill([
                'organization_id' => $organizationId,
                'user_id' => $user->getKey(),
                'operation' => $operation,
                'key_hash' => $keyHash,
                'fingerprint' => $fingerprint,
                'status' => $result['status'],
                'body' => $result['body'],
                'expires_at' => now()->addDay(),
            ])->save();

            if ($concurrentCreates) {
                // Shared organization locks allow independent creates. Serialize their audit appends at commit.
                DB::statement('select pg_advisory_xact_lock(cast(? as bigint))', [$organizationId]);
            }
            $this->audit->append($organizationId, $membership->role, $operation, $result['subject_id'], $result['policy_change'] ?? null);

            $this->inbox->record($operation, $result['subject_id'], $result['policy_change'] ?? null);

            return $stored;
        }, attempts: 3);

        return $stored->status === 204
            ? response()->noContent()
            : response()->json($stored->body, $stored->status);
    }

    public function pruneExpired(): void
    {
        $cutoff = now();

        foreach (Organization::query()->select('id')->lazyById() as $organization) {
            $this->context->run($organization->getKey(), static function () use ($organization, $cutoff): void {
                DB::transaction(static function () use ($organization, $cutoff): void {
                    if (Organization::query()->lockForUpdate()->find($organization->getKey()) !== null) {
                        IdempotencyKey::query()->where('expires_at', '<=', $cutoff)->delete();
                    }
                }, attempts: 3);
            });
        }
    }
}
