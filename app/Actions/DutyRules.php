<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Membership;
use App\Models\Resource;
use App\Tenancy\OrganizationContext;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DutyRules
{
    public function __construct(private readonly OrganizationContext $context, private readonly EvaluatePolicyAction $evaluator) {}

    private function rules(): Builder
    {
        return DB::table('duty_rules')->where('organization_id', $this->context->id() ?? abort(404));
    }

    /** @return array<string,mixed> */
    public function dashboard(): array
    {
        $rules = $this->rules()->orderByDesc('id')->get();
        $resources = Resource::query()->orderBy('name')->pluck('name', 'id');
        $conflicts = $this->conflicts(now());

        return compact('rules', 'resources', 'conflicts');
    }

    /** @return array<string,string> */
    public function conflicts(DateTimeInterface $time, ?int $membership = null): array
    {
        $conflicts = [];
        foreach ($this->rules()->get()->groupBy('resource_id') as $resourceId => $rules) {
            $resources = Resource::query()->whereKey($resourceId)->get();
            if ($resources->isEmpty()) {
                continue;
            }
            $actions = $rules->pluck('first_action')->unique()->values()->all();
            Membership::query()->when($membership, fn ($query) => $query->whereKey($membership))->chunkById(100, function (Collection $members) use ($time, $resources, $resourceId, $actions, &$conflicts): void {
                $rows = $this->evaluator->forMemberships($members, $resources, $actions, $time, false);
                foreach ($members as $member) {
                    foreach ($rows[$member->id][$resourceId] as $cell) {
                        foreach ($cell['duty_conflicts'] as $rule) {
                            $conflicts[$rule.':'.$member->id] = 'Rule #'.$rule.' · user #'.$member->user_id;
                        }
                    }
                }
            });
        }

        return $conflicts;
    }

    /** @param array<string,string> $before */
    public function rejectNew(array $before, DateTimeInterface $time, ?int $membership = null): void
    {
        $new = array_diff_key($this->conflicts($time, $membership), $before);
        if ($new) {
            $rule = $this->rules()->find((int) explode(':', array_key_first($new))[0]);
            throw ValidationException::withMessages(['duties' => "Separation of duties rule #{$rule->id} prevents granting both {$rule->first_action} and {$rule->second_action} on resource #{$rule->resource_id}."]);
        }
    }

    /** @param array<string,mixed> $fields
     * @return array<string,mixed> */
    public function preview(array $fields): array
    {
        $resource = Resource::query()->findOrFail($fields['resource_id']);
        $pair = [$fields['first_action'], $fields['second_action']];
        sort($pair, SORT_STRING);
        [$first,$second] = $pair;
        if ($this->rules()->where('resource_id', $resource->id)->where('first_action', $first)->where('second_action', $second)->exists()) {
            throw ValidationException::withMessages(['first_action' => 'This pair is already protected.']);
        }
        $affected = [];
        $now = now();
        Membership::query()->with('user:id,name')->chunkById(100, function (Collection $members) use ($pair, $resource, &$affected, $now): void {
            $rows = $this->evaluator->forMemberships($members, new Collection([$resource]), $pair, $now, false);
            foreach ($members as $member) {
                $cells = $rows[$member->id][$resource->id];
                foreach ($cells as $cell) {
                    if (! $cell['allowed'] && ! $cell['duty_conflicts']) {
                        continue 2;
                    }
                }
                $affected[] = $member->user->name.' #'.$member->user_id;
            }
        });
        $reason = $fields['reason'];
        $preview = hash_hmac('sha256', json_encode([$resource->organization_id, $resource->id, $pair, $reason, $affected], JSON_THROW_ON_ERROR), config('app.key'));

        return compact('first', 'second', 'resource', 'affected', 'preview', 'reason');
    }

    /** @param array<string,mixed> $fields */
    public function activate(array $fields, int $creator): int
    {
        $check = $this->preview($fields);
        if ($check['affected'] || ! hash_equals($check['preview'], $fields['preview'])) {
            throw ValidationException::withMessages(['preview' => 'Preview again and resolve existing conflicts before activation.']);
        }

        return $this->rules()->insertGetId(['organization_id' => $this->context->id(), 'resource_id' => $check['resource']->id, 'first_action' => $check['first'], 'second_action' => $check['second'], 'reason' => $check['reason'], 'creator_id' => $creator, 'created_at' => now()]);
    }

    public function remove(int $id): int
    {
        abort_unless($this->rules()->where('id', $id)->delete(), 404);

        return $id;
    }
}
