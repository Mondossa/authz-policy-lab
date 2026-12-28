<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\SendInvitation;
use App\Models\IdempotencyKey;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageInvitation
{
    public function __construct(private readonly OrganizationContext $context, private readonly AuditTrail $audit, private readonly NotificationInbox $inbox) {}

    /** @param array<string,mixed> $fields */
    public function invite(Organization $organization, array $fields): Invitation
    {
        $email = strtolower($fields['email']);
        if (Membership::query()->whereHas('user', static fn ($query) => $query->whereRaw('lower(email) = ?', [$email]))->exists()) {
            throw ValidationException::withMessages(['email' => 'This account is already a member.']);
        }
        $previous = Invitation::query()->where('email', $email)->first();
        if ($previous?->expires_at->isFuture()) {
            throw ValidationException::withMessages(['email' => 'An invitation is pending. Revoke it before sending another.']);
        }
        if (! SendInvitation::canDeliver()) {
            throw ValidationException::withMessages(['email' => 'Invitation email is unavailable. Configure a delivery mailer such as SMTP first.']);
        }
        $previous?->delete();
        $invite = new Invitation;
        $invite->forceFill(['organization_id' => $organization->id, 'email' => $email, 'role' => $fields['role'], 'expires_at' => now()->addWeek()])->save();
        SendInvitation::dispatch($organization->id, $invite->id)->onConnection('audit')->beforeCommit();

        return $invite;
    }

    public function revoke(string $id): Invitation
    {
        $invite = Invitation::query()->where('expires_at', '>', now())->findOrFail($id);
        $invite->delete();

        return $invite;
    }

    public function pending(int $organizationId, int $invitationId): Invitation
    {
        return $this->context->run($organizationId, static fn (): Invitation => Invitation::query()->with('organization')->where('expires_at', '>', now())->findOrFail($invitationId));
    }

    /** @param array{idempotency_key:string,name?:string,password?:string} $fields */
    public function accept(int $organizationId, int $invitationId, ?User $actor, array $fields): User
    {
        return $this->context->run($organizationId, fn (): User => DB::transaction(function () use ($organizationId, $invitationId, $actor, $fields): User {
            Organization::query()->lockForUpdate()->findOrFail($organizationId);
            $operation = 'playground.invitations.accept';
            $keyHash = hash('sha256', $fields['idempotency_key']);
            $fingerprint = hash('sha256', json_encode([$organizationId, $invitationId, $fields['name'] ?? null], JSON_THROW_ON_ERROR));
            if ($actor) {
                $prior = IdempotencyKey::query()->where('user_id', $actor->id)->where('operation', $operation)->where('key_hash', $keyHash)->first();
                if ($prior) {
                    abort_if($prior->expires_at->isPast(), 409);
                    abort_unless(hash_equals($prior->fingerprint, $fingerprint), 422);

                    return $actor;
                }
            }
            $invite = Invitation::query()->where('expires_at', '>', now())->lockForUpdate()->findOrFail($invitationId);
            if ($actor) {
                abort_unless(strtolower($actor->email) === $invite->email, 403);
                $user = $actor;
            } else {
                if (User::query()->whereRaw('lower(email) = ?', [$invite->email])->exists()) {
                    throw ValidationException::withMessages(['email' => 'Sign in to your existing account and reopen the invitation.']);
                }
                try {
                    $user = User::query()->create(['email' => $invite->email, 'name' => $fields['name'], 'password' => $fields['password']]);
                } catch (UniqueConstraintViolationException) {
                    throw ValidationException::withMessages(['email' => 'This account was just created. Sign in and reopen the invitation.']);
                }
            }
            abort_if(Membership::query()->whereBelongsTo($user)->exists(), 409, 'Already a member.');
            $membership = new Membership(['role' => $invite->role]);
            $membership->organization()->associate($organizationId);
            $membership->user()->associate($user);
            $membership->save();
            app(DutyRules::class)->rejectNew([], now(), $membership->id);
            $invite->delete();
            (new IdempotencyKey)->forceFill([
                'organization_id' => $organizationId,
                'user_id' => $user->id,
                'operation' => $operation,
                'key_hash' => $keyHash,
                'fingerprint' => $fingerprint,
                'status' => 204,
                'body' => null,
                'expires_at' => now()->addDay(),
            ])->save();
            $this->inbox->joined($membership);
            $this->audit->append($organizationId, $invite->role, $operation, $membership->id);

            return $user;
        }, attempts: 3));
    }
}
