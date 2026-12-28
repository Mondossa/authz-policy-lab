<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganizationRole;
use App\Models\AccessRequest;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\PolicyVersion;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NotificationInbox
{
    public function __construct(private readonly OrganizationContext $context) {}

    /** @param array<string,mixed>|null $policy */
    public function record(string $operation, int $subject, ?array $policy): void
    {
        $operation = Str::after($operation, 'playground.');
        if ($operation === 'memberships.invite') {
            $invite = Invitation::query()->findOrFail($subject);
            $user = User::query()->whereRaw('lower(email) = ?', [$invite->email])->first();
            if ($user) {
                DB::table('inbox_items')->insert([
                    'organization_id' => $invite->organization_id, 'user_id' => $user->id,
                    'invitation_id' => $invite->id, 'kind' => 'invitation',
                    'message' => 'You were invited to join as '.str($invite->role->value)->headline().'.',
                    'available_at' => now(),
                ]);
            }
        } elseif (str_starts_with($operation, 'access.')) {
            $request = AccessRequest::query()->findOrFail($subject);
            $permission = $request->action.' access to '.$request->resource_name;
            if ($operation === 'access.store') {
                $this->deliver('requested', 'Review request #'.$subject.' for '.$permission, [OrganizationRole::OrgOwner->value], $request);
            } else {
                $this->deliver($request->decision, ucfirst($request->action).' access '.$request->decision.' for '.$request->resource_name, [], $request);
                if ($request->decision === 'approved') {
                    $this->deliver('expired', 'Temporary '.$request->action.' access expired for '.$request->resource_name, [], $request);
                }
            }
        } elseif ($policy && str_starts_with($operation, 'policies.')) {
            $resource = Resource::query()->findOrFail($policy['resource_id']);
            $previous = PolicyVersion::query()->where('policy_id', $subject)->latest('id')->skip(1)->first();
            $roles = array_filter([
                OrganizationRole::OrgOwner->value, OrganizationRole::OrgAdmin->value, OrganizationRole::Auditor->value,
                $policy['role'], $previous?->definition['role'] ?? null,
            ]);
            $verb = match ($operation) {
                'policies.store' => 'created',
                'policies.destroy' => 'deleted',
                'policies.restore' => 'restored',
                default => 'updated',
            };
            $this->deliver('policy', 'Policy '.$verb.' for '.$resource->name.' ('.$policy['action'].').', $roles);
        }
    }

    /** @param array<int,string> $roles */
    private function deliver(string $kind, string $message, array $roles, ?AccessRequest $request = null): void
    {
        $recipients = Membership::query()->select(['organization_id', 'user_id', 'id']);
        if ($roles !== []) {
            $recipients->whereIn('role', $roles);
        } else {
            $recipients->whereKey($request->membership_id)->where('user_id', $request->user_id);
        }

        DB::table('inbox_items')->insertUsing(
            ['organization_id', 'user_id', 'membership_id', 'kind', 'message', 'access_request_id', 'available_at'],
            $recipients->selectRaw('?, ?, ?, ?', [$kind, $message, $request?->id, $kind === 'expired' ? $request->expires_at : now()])->toBase()
        );
    }

    public function joined(Membership $membership): void
    {
        abort_unless($this->context->id() === $membership->organization_id, 404);
        DB::table('inbox_items')->insert([
            'organization_id' => $membership->organization_id, 'user_id' => $membership->user_id,
            'membership_id' => $membership->id, 'kind' => 'joined', 'message' => 'Invitation accepted. You joined as '.str($membership->role->value)->headline().'.',
            'available_at' => now(),
        ]);
    }

    /** The inbox spans only this account's active memberships and its own pending invitations. */
    public function visible(User $user): Builder
    {
        return DB::table('inbox_items as n')
            ->join('organizations as o', 'o.id', '=', 'n.organization_id')
            ->leftJoin('memberships as m', 'm.id', '=', 'n.membership_id')
            ->leftJoin('invitations as i', 'i.id', '=', 'n.invitation_id')
            ->leftJoin('access_requests as a', 'a.id', '=', 'n.access_request_id')
            ->where('n.user_id', $user->id)->where('n.available_at', '<=', now())
            ->where(static function (Builder $query) use ($user): void {
                $query->where(static function (Builder $member): void {
                    $member->whereColumn('m.user_id', 'n.user_id')->whereColumn('m.organization_id', 'n.organization_id')
                        ->whereNull('n.invitation_id')
                        ->where(static fn (Builder $q) => $q->where('n.kind', '!=', 'requested')->orWhere('m.role', OrganizationRole::OrgOwner->value))
                        ->where(static fn (Builder $q) => $q->whereNotIn('n.kind', ['approved', 'rejected', 'expired'])->orWhere('m.role', OrganizationRole::Member->value))
                        ->where(static fn (Builder $q) => $q->whereNull('n.access_request_id')->orWhereColumn('a.organization_id', 'n.organization_id'))
                        ->where(static fn (Builder $q) => $q->where('n.kind', '!=', 'expired')->orWhereNull('a.cancelled_at'));
                })->orWhere(static function (Builder $invite) use ($user): void {
                    $invite->where('n.kind', 'invitation')->whereNull('n.membership_id')
                        ->whereColumn('i.organization_id', 'n.organization_id')
                        ->where('i.email', strtolower($user->email))->where('i.expires_at', '>', now());
                });
            });
    }

    /** @return array{unread:int,revision:string} */
    public function summary(User $user): array
    {
        $state = $this->visible($user)->selectRaw('count(*) as total, max(n.id) as latest, count(n.read_at) as seen, max(n.available_at) as newest, max(n.read_at) as last_read')->first();

        return ['unread' => $state->total - $state->seen, 'revision' => hash('sha256', json_encode($state, JSON_THROW_ON_ERROR))];
    }

    public function readKey(User $user, int $id): string
    {
        // A read receipt has exactly one payload per account and item.
        return hash('sha256', json_encode(['notifications.read', $user->id, $id], JSON_THROW_ON_ERROR));
    }

    public function markRead(User $user, int $id, mixed $key): void
    {
        $item = $this->visible($user)->where('n.id', $id)->firstOrFail(['n.id', 'n.organization_id']);
        abort_unless(is_string($key) && hash_equals($this->readKey($user, $id), $key), 422);

        DB::table('inbox_items')->where('organization_id', $item->organization_id)
            ->where('user_id', $user->id)->where('id', $item->id)->whereNull('read_at')->update(['read_at' => now()]);
    }
}
