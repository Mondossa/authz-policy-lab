<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganizationRole;
use App\Models\AccessRequest;
use App\Models\AuditLog;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use App\Tenancy\OrganizationContext;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class SecurityDashboard
{
    private const PAGE_SIZE = 10;

    public function __construct(private readonly OrganizationContext $context, private readonly EvaluatePolicyAction $evaluate, private readonly AccessReviews $reviews) {}

    /** @return array<string,mixed> */
    public function handle(Organization $organization): array
    {
        abort_unless($this->context->id() === $organization->id, 404);
        $asOf = now('UTC')->toImmutable();
        $categories = [
            'access' => 'Potentially excessive access',
            'duties' => 'Conflicting duties',
            'activity' => 'Suspicious activity',
            'overdue' => 'Overdue access reviews',
        ];
        $totals = array_fill_keys(array_keys($categories), 0);
        $items = array_fill_keys(array_keys($categories), []);
        $pages = [];
        foreach ($categories as $key => $label) {
            $pages[$key] = LengthAwarePaginator::resolveCurrentPage($key);
        }
        foreach ([$this->permissions($organization->id, $asOf), $this->activity($asOf), $this->overdue($asOf)] as $findings) {
            foreach ($findings as $key => $finding) {
                $position = $totals[$key]++;
                if (intdiv($position, self::PAGE_SIZE) + 1 === $pages[$key]) {
                    $items[$key][] = $finding;
                }
            }
        }
        $sections = [];
        foreach ($categories as $key => $label) {
            $sections[$key] = (new LengthAwarePaginator($items[$key], $totals[$key], self::PAGE_SIZE, $pages[$key], [
                'path' => route('playground.security', $organization), 'pageName' => $key,
            ]))->appends($pages)->fragment($key);
        }

        return compact('asOf', 'categories', 'sections', 'totals');
    }

    /** @return Generator<string,array<string,mixed>> */
    private function permissions(int $tenant, CarbonImmutable $asOf): Generator
    {
        $rules = DB::table('duty_rules')->where('organization_id', $tenant)->get()->keyBy('id');
        $resourceCount = Resource::query()->count();
        $writes = [];
        foreach (Resource::query()->select(['id', 'name', 'owner_id', 'organization_id'])->lazyById(12)->chunk(12) as $batch) {
            $resources = new Collection($batch->values()->all());
            $ids = $resources->modelKeys();
            $actions = Policy::query()->whereIntegerInRaw('resource_id', $ids)->distinct()->pluck('action')
                ->merge(DB::table('team_grants')->where('organization_id', $tenant)->whereIntegerInRaw('resource_id', $ids)->distinct()->pluck('action'))
                ->merge(['read', 'write'])->unique()->sort()->values()->all();
            foreach (Membership::query()->with('user:id,name')->lazyById(50)->chunk(50) as $group) {
                $members = new Collection($group->values()->all());
                foreach (array_chunk($actions, 20) as $subset) {
                    $rows = $this->evaluate->forMemberships($members, $resources, $subset, $asOf);
                    foreach ($members as $member) {
                        $person = $member->user->name.' #'.$member->user_id.' · '.str($member->role->value)->headline();
                        foreach ($resources as $resource) {
                            foreach ($rows[$member->id][$resource->id] as $action => $cell) {
                                $target = $resource->name.' #'.$resource->id;
                                foreach ($cell['duty_conflicts'] as $id) {
                                    $rule = $rules->get($id);
                                    if ($rule && $rule->first_action === $action) {
                                        yield 'duties' => ['title' => $person, 'detail' => $target.' · '.$rule->first_action.' + '.$rule->second_action, 'evidence' => 'Rule #'.$id.' blocks both actions. '.$rule->reason];
                                    }
                                }
                                if (! $cell['allowed']) {
                                    continue;
                                }
                                $sources = $this->sources($cell);
                                $unexpected = $action === 'write' && in_array($member->role, [OrganizationRole::Viewer, OrganizationRole::Auditor], true);
                                if ($unexpected || count($sources) > 1) {
                                    yield 'access' => ['title' => $person, 'detail' => $target.' · '.$action, 'evidence' => ($unexpected ? 'Write access on a viewer or auditor account. ' : 'Multiple active grants. ').implode(' · ', $sources), 'resource' => $resource->id, 'action' => $action];
                                }
                                if ($action === 'write' && $resourceCount >= 3 && $member->role === OrganizationRole::Member) {
                                    $writes[$member->id] = ($writes[$member->id] ?? 0) + 1;
                                    if ($writes[$member->id] === $resourceCount) {
                                        yield 'access' => ['title' => $person, 'detail' => 'Write access to all '.$resourceCount.' resources', 'evidence' => 'Check whether this member needs organization-wide write access.', 'action' => 'write'];
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    /** @param array<string,mixed> $cell
     * @return list<string> */
    private function sources(array $cell): array
    {
        $sources = [];
        foreach ($cell['rules'] as $rule) {
            if ($rule['mismatch'] === null) {
                $sources[] = 'Policy #'.$rule['policy']->id;
            }
        }
        foreach ($cell['teams'] as $team) {
            $sources[] = 'Team '.$team['name'];
        }
        foreach ($cell['custom_roles'] as $role) {
            $sources[] = 'Custom role '.$role['name'];
        }
        if ($cell['temporary']) {
            $sources[] = 'Temporary until '.$cell['expires_at']->utc()->toDateTimeString().' UTC';
        }

        return $sources;
    }

    /** @return Generator<string,array<string,mixed>> */
    private function activity(CarbonImmutable $asOf): Generator
    {
        $start = $asOf->subDay();
        $changes = AuditLog::query()->whereBetween('recorded_at', [$start->format('Y-m-d\TH:i:s\Z'), $asOf->format('Y-m-d\TH:i:s\Z')])
            ->whereIn('action', ['policies.store', 'policies.update', 'policies.destroy', 'playground.policies.store', 'playground.policies.update', 'playground.policies.destroy', 'playground.policies.restore'])
            ->selectRaw('subject_id, count(*) as events, max(recorded_at) as latest, max(sequence) as last_sequence')
            ->groupBy('subject_id')->havingRaw('count(*) >= 3')->orderByDesc('last_sequence')->cursor();
        foreach ($changes as $change) {
            yield 'activity' => ['title' => 'Repeated policy changes', 'detail' => 'Policy #'.$change->subject_id.' · '.$change->events.' changes in 24 hours', 'evidence' => 'Latest event #'.$change->last_sequence.' · '.$change->latest, 'history' => true];
        }
        $requests = AccessRequest::query()->where('decision', 'rejected')->whereBetween('decided_at', [$start, $asOf])
            ->selectRaw('user_id, resource_id, action, count(*) as requests, max(decided_at) as latest')
            ->groupBy('user_id', 'resource_id', 'action')->havingRaw('count(*) >= 3')->orderByDesc('latest')->orderBy('user_id')->orderBy('resource_id')->orderBy('action')->cursor();
        foreach ($requests as $request) {
            yield 'activity' => ['title' => 'Repeated access rejections', 'detail' => 'User #'.$request->user_id.' · '.$request->action.' on resource #'.$request->resource_id, 'evidence' => $request->requests.' rejected requests in 24 hours. Latest decision '.$request->latest.' UTC.'];
        }
    }

    /** @return Generator<string,array<string,mixed>> */
    private function overdue(CarbonImmutable $asOf): Generator
    {
        $campaigns = $this->reviews->campaigns()->where('due_on', '<', $asOf->toDateString())->reorder('due_on')->orderBy('id')->cursor();
        foreach ($campaigns as $campaign) {
            if ($campaign->remaining > 0) {
                yield 'overdue' => ['title' => $campaign->name, 'detail' => 'Due '.$campaign->due_on.' · '.$campaign->remaining.' of '.$campaign->total.' unresolved', 'evidence' => 'Campaign #'.$campaign->id.' · Follow up with an owner to resolve pending or flagged permissions.', 'campaign' => $campaign->id];
            }
        }
    }
}
