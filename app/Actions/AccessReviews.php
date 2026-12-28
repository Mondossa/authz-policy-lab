<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\AccessRequest;
use App\Models\Membership;
use App\Models\Policy;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

class AccessReviews
{
    public function __construct(private readonly OrganizationContext $context, private readonly EvaluatePolicyAction $evaluate) {}

    private function tenant(): int
    {
        return $this->context->id() ?? abort(404);
    }

    private function table(string $name): Builder
    {
        return DB::table('review_'.$name)->where('organization_id', $this->tenant());
    }

    public function campaigns(): Builder
    {
        return $this->table('campaigns')->select('review_campaigns.*')
            ->selectSub($this->table('items')->whereColumn('campaign_id', 'review_campaigns.id')->selectRaw('count(*)'), 'total')
            ->selectSub($this->table('items')->whereColumn('campaign_id', 'review_campaigns.id')->whereIn('status', ['pending', 'flag'])->selectRaw('count(*)'), 'remaining')
            ->selectSub($this->table('items')->whereColumn('campaign_id', 'review_campaigns.id')->where('status', 'superseded')->selectRaw('count(*)'), 'changed')
            ->latest('id');
    }

    /** @return array<string,mixed> */
    public function details(int $id, bool $report = false): array
    {
        return DB::transaction(function () use ($id, $report): array {
            $this->table('campaigns')->where('id', $id)->sharedLock()->first() ?? abort(404);

            return $this->snapshot($id, $report);
        });
    }

    /** @return array<string,mixed> */
    private function snapshot(int $id, bool $report): array
    {
        $campaign = $this->campaigns()->find($id) ?? abort(404);
        $query = $this->table('items')->where('campaign_id', $id)->orderByRaw("case when status in ('pending','flag') then 0 else 1 end")->orderBy('id');
        $items = $report ? $query->get() : $query->paginate(15, ['*'], 'permissions');
        foreach ($items as $item) {
            $item->sources = json_decode($item->sources, true, flags: JSON_THROW_ON_ERROR);
        }
        $history = $this->table('events')->where('campaign_id', $id)->latest('id');
        $events = $report ? $history->get() : $history->paginate(25, ['*'], 'history');
        $state = $campaign->remaining ? 'In review' : ($campaign->changed ? 'Closed with changes' : 'Certified');

        return compact('campaign', 'items', 'events', 'state');
    }

    /** @param array<string,mixed> $fields */
    public function create(User $actor, array $fields): int
    {
        $time = now()->utc();
        $id = $this->table('campaigns')->insertGetId(['organization_id' => $this->tenant(), 'creator_id' => $actor->id, 'creator' => $actor->name, 'name' => $fields['name'], 'due_on' => $fields['due_on'], 'created_at' => $time]);
        $count = 0;
        Resource::query()->chunkById(10, function (Collection $resources) use ($time, $id, &$count): void {
            $actions = Policy::query()->whereIntegerInRaw('resource_id', $resources->modelKeys())->distinct()->pluck('action')->merge(DB::table('team_grants')->where('organization_id', $this->tenant())->whereIntegerInRaw('resource_id', $resources->modelKeys())->distinct()->pluck('action'))->merge(['read', 'write'])->unique()->values()->all();
            foreach (array_chunk($actions, 25) as $batch) {
                Membership::query()->with('user:id,name')->chunkById(50, function (Collection $members) use ($resources, $batch, $time, $id, &$count): void {
                    $rows = $this->evaluate->forMemberships($members, $resources, $batch, $time);
                    $records = [];
                    foreach ($resources as $resource) {
                        foreach ($members as $member) {
                            foreach ($rows[$member->id][$resource->id] as $action => $cell) {
                                if (! $cell['allowed']) {
                                    continue;
                                }
                                $records[] = ['organization_id' => $this->tenant(), 'campaign_id' => $id, 'membership_id' => $member->id, 'user_id' => $member->user_id, 'person' => $member->user->name, 'role' => $member->role->value, 'resource_id' => $resource->id, 'resource_name' => $resource->name, 'action' => $action, 'sources' => $this->sources($cell)];
                            }
                        }
                    }
                    foreach (array_chunk($records, 75) as $chunk) {
                        $this->table('items')->insert($chunk);
                    }
                    $count += count($records);
                });
            }
        });
        if (! $count) {
            throw ValidationException::withMessages(['name' => 'There are no effective resource permissions to review.']);
        }

        return $id;
    }

    /** @param array<string,mixed> $cell */
    private function sources(array $cell): string
    {
        $policies = [];
        foreach ($cell['rules'] as $rule) {
            if ($rule['mismatch'] === null) {
                $policy = $rule['policy'];
                $policies[] = ['id' => $policy->id, 'owner_only' => $policy->owner_only, 'environment' => $policy->environment, 'starts_at' => $policy->starts_at?->toISOString(), 'ends_at' => $policy->ends_at?->toISOString()];
            }
        }

        $teams = $cell['teams'] ? ['teams' => $cell['teams']] : [];

        if ($cell['custom_roles']) {
            $teams['custom_roles'] = $cell['custom_roles'];
        }

        return json_encode($teams + ['policies' => $policies, 'grant_id' => $cell['temporary'] ? $cell['grant_id'] : null, 'temporary_until' => $cell['temporary'] ? $cell['expires_at']->toISOString() : null], JSON_THROW_ON_ERROR);
    }

    private function item(int $campaign, int $id): stdClass
    {
        $item = $this->table('items')->where('campaign_id', $campaign)->find($id) ?? abort(404);
        abort_unless(in_array($item->status, ['pending', 'flag'], true), 409, 'This permission was already reviewed.');

        return $item;
    }

    /** @return array{item:stdClass,changed:bool,preview:string,sources:array<string,mixed>} */
    public function preview(int $campaign, int $id): array
    {
        $item = $this->item($campaign, $id);
        $members = Membership::query()->whereKey($item->membership_id)->where('user_id', $item->user_id)->where('role', $item->role)->get();
        $resources = Resource::query()->whereKey($item->resource_id)->get();
        $rows = $this->evaluate->forMemberships($members, $resources, [$item->action], now());
        $cell = $rows[$item->membership_id][$item->resource_id][$item->action] ?? null;
        $changed = ! ($cell['allowed'] ?? false) || $this->sources($cell) !== $item->sources;
        $sources = json_decode($item->sources, true, flags: JSON_THROW_ON_ERROR);
        $preview = hash_hmac('sha256', json_encode([$this->tenant(), $campaign, $id, $item->status, $item->sources], JSON_THROW_ON_ERROR), config('app.key'));

        return compact('item', 'changed', 'preview', 'sources');
    }

    /** @param array<string,mixed> $fields */
    public function decide(User $actor, int $campaign, int $id, array $fields): int
    {
        $this->table('campaigns')->where('id', $campaign)->lockForUpdate()->first() ?? abort(404);
        $impact = $this->preview($campaign, $id);
        $item = $impact['item'];
        $decision = $fields['decision'];
        abort_if($impact['changed'] !== ($decision === 'superseded'), 409, 'Access changed. Reopen the review and check the current permission.');
        abort_if($item->status === 'flag' && $decision === 'flag', 409);
        if ($decision === 'revoke') {
            abort_unless(hash_equals($impact['preview'], $fields['preview']), 409, 'Preview the revocation again.');
            foreach (array_merge($impact['sources']['teams'] ?? [], $impact['sources']['custom_roles'] ?? []) as $team) {
                $this->table('team_exclusions')->insert(['organization_id' => $this->tenant(), 'membership_id' => $item->membership_id, 'team_grant_id' => $team['grant_id']]);
            }
            foreach ($impact['sources']['policies'] as $policy) {
                $this->table('exclusions')->insert(['organization_id' => $this->tenant(), 'membership_id' => $item->membership_id, 'policy_id' => $policy['id'], 'role' => $item->role, 'action' => $item->action]);
            }
            if ($impact['sources']['temporary_until']) {
                AccessRequest::query()->where('membership_id', $item->membership_id)->where('user_id', $item->user_id)
                    ->where('resource_id', $item->resource_id)->where('action', $item->action)->where('decision', 'approved')
                    ->whereNull('cancelled_at')->where('decided_at', '<=', now())->where('expires_at', '>', now())
                    ->update(['cancelled_at' => now(), 'cancellation_reason' => 'Access review #'.$campaign]);
            }
            abort_if($this->evaluate->forSubject($item->user_id, Resource::query()->findOrFail($item->resource_id), $item->action), 409, 'Access changed during review.');
        }
        $this->table('items')->where('id', $id)->update(['status' => $decision]);

        return $this->table('events')->insertGetId(['organization_id' => $this->tenant(), 'campaign_id' => $campaign, 'item_id' => $id, 'reviewer_id' => $actor->id, 'reviewer' => $actor->name, 'decision' => $decision, 'justification' => $fields['justification'], 'created_at' => now()->utc()]);
    }
}
