<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Policy;
use App\Tenancy\OrganizationContext;
use Illuminate\Support\Facades\DB;

class PermissionMatrix
{
    public function __construct(private readonly EvaluatePolicyAction $evaluate, private readonly OrganizationContext $context) {}

    /**
     * @param  array{person?:?string,custom_role?:?string,role?:?string,resource?:?string,resource_id?:?string,action?:?string,people_page?:string,resources_page?:string}  $filters
     * @return array<string, mixed>
     */
    public function handle(Organization $organization, array $filters): array
    {
        abort_unless($this->context->id() === $organization->id, 404);

        $customRoles = DB::table('teams')->where('organization_id', $organization->id)->where('kind', 'custom_role')->orderBy('name')->pluck('name', 'id');
        $assignments = DB::table('team_members')->where('organization_id', $organization->id)->whereIntegerInRaw('team_id', $customRoles->keys()->all());
        $people = Membership::query()->join('users', 'memberships.user_id', '=', 'users.id');
        if (isset($filters['person'])) {
            $people->whereLike('users.name', '%'.$filters['person'].'%');
        }
        if (isset($filters['role'])) {
            $people->where('memberships.role', $filters['role']);
        }

        if (isset($filters['custom_role'])) {
            abort_unless($customRoles->has((int) $filters['custom_role']), 404);
            $people->whereIn('memberships.id', (clone $assignments)->where('team_id', $filters['custom_role'])->select('membership_id'));
        }
        $members = $people->orderBy('users.name')->orderBy('memberships.id')
            ->paginate(15, ['memberships.*', 'users.name'], 'people_page')->appends($filters);

        $assignedRoles = $assignments->whereIntegerInRaw('membership_id', $members->getCollection()->modelKeys())->get(['membership_id', 'team_id'])->groupBy('membership_id');
        $catalog = $organization->resources();
        if (isset($filters['resource_id'])) {
            $catalog->whereKey($filters['resource_id']);
        } elseif (isset($filters['resource'])) {
            $catalog->whereLike('name', '%'.$filters['resource'].'%');
        }
        $resources = $catalog->orderBy('name')->orderBy('id')
            ->paginate(3, ['id', 'organization_id', 'name', 'owner_id'], 'resources_page')->appends($filters);
        abort_if(isset($filters['resource_id']) && $resources->total() === 0, 404);

        $roles = OrganizationRole::cases();
        $actions = isset($filters['action']) ? [$filters['action']] : ['read', 'write'];
        $customActions = Policy::query()->whereNotIn('action', ['read', 'write'])
            ->distinct()->orderBy('action')->limit(100)->pluck('action');
        $customActions = $customActions->merge(DB::table('team_grants')->where('organization_id', $organization->id)->whereNotIn('action', ['read', 'write'])->distinct()->orderBy('action')->limit(100)->pluck('action'))->unique()->sort();
        $asOf = now()->utc();
        $environment = app()->environment();
        $rows = $this->evaluate->forMemberships($members->getCollection(), $resources->getCollection(), $actions, $asOf);

        return compact('organization', 'customRoles', 'assignedRoles', 'members', 'resources', 'roles', 'filters', 'actions', 'customActions', 'asOf', 'environment', 'rows');
    }
}
