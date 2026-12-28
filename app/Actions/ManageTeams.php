<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Membership;
use App\Models\Resource;
use App\Tenancy\OrganizationContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ManageTeams
{
    public function __construct(private readonly OrganizationContext $context) {}

    private function tenant(): int
    {
        return $this->context->id() ?? abort(404);
    }

    private function table(string $name): Builder
    {
        return DB::table($name)->where($name.'.organization_id', $this->tenant());
    }

    /** @return array<string,mixed> */
    public function dashboard(?int $id, bool $customRoles): array
    {
        $teams = $this->table('teams')->where('kind', $customRoles ? 'custom_role' : 'team')->orderBy('name')->get();
        $team = $id === null ? $teams->first() : ($teams->firstWhere('id', $id) ?? abort(404));
        if (! $team) {
            return compact('teams', 'team');
        }
        $people = Membership::query()->join('users', 'users.id', '=', 'memberships.user_id')->orderBy('users.name')->get(['memberships.*', 'users.name']);
        $members = $this->table('team_members')->where('team_id', $team->id)->pluck('id', 'membership_id');
        $resources = Resource::query()->orderBy('name')->pluck('name', 'id');
        $grants = $this->table('team_grants')->where('team_id', $team->id)->orderBy('resource_id')->orderBy('action')->get();

        return compact('teams', 'team', 'people', 'members', 'resources', 'grants');
    }

    /** @param array<string,mixed> $fields */
    public function handle(string $operation, ?int $id, ?int $entry, array $fields): int
    {
        $tenant = $this->tenant();
        [$category,$command] = explode('.', $operation, 2);
        $kind = match ($category) {
            'roles' => 'custom_role','teams' => 'team'
        };
        $label = $kind === 'custom_role' ? 'custom role' : 'team';
        $groups = $this->table('teams')->where('kind', $kind);
        if ($command === 'store') {
            $name = Str::squish($fields['name']);
            $normalized = Str::lower($name);
            if ($name === '' || $groups->where('normalized', $normalized)->exists()) {
                throw ValidationException::withMessages(['name' => "Choose a unique, non-empty {$label} name."]);
            }

            return $this->table('teams')->insertGetId(['organization_id' => $tenant, 'kind' => $kind, 'name' => $name, 'normalized' => $normalized]);
        }
        $team = $groups->where('id', $id);
        abort_unless($team->exists(), 404);
        if ($command === 'destroy') {
            $team->delete();

            return $id;
        }
        $isMember = in_array($command, ['join', 'leave'], true);
        $records = $this->table($isMember ? 'team_members' : 'team_grants')->where('team_id', $id);
        if (in_array($command, ['leave', 'revoke'], true)) {
            abort_unless($records->where('id', $entry)->delete(), 404);

            return $entry;
        }
        $values = $isMember ? ['membership_id' => Membership::query()->findOrFail($fields['membership_id'])->id] :
        ['resource_id' => Resource::query()->findOrFail($fields['resource_id'])->id, 'action' => $fields['action']];
        if ($records->where($values)->exists()) {
            throw ValidationException::withMessages(['team' => $isMember ? "This person already has this {$label} assignment." : "This {$label} already has that grant."]);
        }

        return $records->insertGetId(['organization_id' => $tenant, 'team_id' => $id] + $values);
    }
}
