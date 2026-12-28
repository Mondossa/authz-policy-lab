@extends('playground-layout')

@section('title', 'Permission matrix')

@section('content')
    <nav aria-label="Breadcrumb" class="mb-6 flex flex-wrap gap-2 text-sm text-slate-600">
        <a href="{{ route('playground.index') }}" class="underline underline-offset-4">Organizations</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('playground.organization', $organization) }}" class="underline underline-offset-4">{{ $organization->name }}</a>
    </nav>
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="text-3xl font-semibold tracking-tight sm:text-4xl">Permission matrix</h1>
        <a href="{{ route('playground.permissions.index', [$organization, ...$filters]) }}" class="rounded-md border border-stone-300 bg-white px-4 py-2 text-sm font-semibold hover:border-teal-800">Refresh decisions</a>
    </div>
    <p class="mt-3 text-sm text-slate-600">Snapshot at {{ $asOf->toDateTimeString() }} UTC in <strong>{{ $environment }}</strong>. Expand a decision to see the rules behind it. All dates are UTC.</p>
    @if ($errors->any())
        <p role="alert" class="mt-4 rounded-xl bg-rose-50 p-4 text-rose-900">{{ $errors->first() }}</p>
    @endif
    <form method="GET" action="{{ route('playground.permissions.index', $organization) }}" class="mt-6 grid gap-4 rounded-2xl border border-stone-200 bg-white p-5 text-sm sm:grid-cols-2 lg:grid-cols-4">
        <label class="grid gap-2 font-medium">Person
            <input name="person" maxlength="100" value="{{ $filters['person'] ?? '' }}" placeholder="Search names" class="min-w-0 rounded-md border border-slate-300 p-2.5">
        </label>
        <label class="grid gap-2 font-medium">Role
            <select name="role" class="min-w-0 rounded-md border border-slate-300 bg-white p-2.5">
                <option value="">All roles</option>
                @foreach ($roles as $role)
                    <option value="{{ $role->value }}" @selected(($filters['role'] ?? null) === $role->value)>{{ str($role->value)->headline() }}</option>
                @endforeach
            </select>
        </label>
        <label class="grid gap-2 font-medium">Resource
            @if (isset($filters['resource_id']))
                <input type="hidden" name="resource_id" value="{{ $filters['resource_id'] }}">
                <a class="truncate rounded-md border border-teal-300 bg-teal-50 p-2.5 text-teal-950 underline" href="{{ route('playground.permissions.index', [$organization, ...Arr::except($filters, ['resource_id', 'resource', 'resources_page'])]) }}">Show all resources</a>
            @else
                <input name="resource" maxlength="100" value="{{ $filters['resource'] ?? '' }}" placeholder="Search resources" class="min-w-0 rounded-md border border-slate-300 p-2.5">
            @endif
        </label>
        <label class="grid gap-2 font-medium">Action
            <input name="action" list="matrix-actions" spellcheck="false" maxlength="100" value="{{ $filters['action'] ?? '' }}" placeholder="Read and write" class="min-w-0 rounded-md border border-slate-300 p-2.5">
        </label>
        @if ($customRoles->isNotEmpty())
            <label class="grid gap-2 font-medium">Custom role
                <select name="custom_role" class="min-w-0 rounded-md border border-slate-300 bg-white p-2.5">
                    <option value="">Any custom role or none</option>
                    @foreach ($customRoles as $id => $name)
                        <option value="{{ $id }}" @selected(($filters['custom_role'] ?? null) == $id)>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <datalist id="matrix-actions">
            <option value="read"></option>
            <option value="write"></option>
            @foreach ($customActions as $custom)
                <option value="{{ $custom }}"></option>
            @endforeach
        </datalist>
        <div class="flex flex-wrap items-center gap-4 sm:col-span-2 lg:col-span-4">
            <button class="rounded-md bg-teal-800 px-4 py-2.5 font-semibold text-white hover:bg-teal-900">Apply filters</button>
            <a href="{{ route('playground.permissions.index', $organization) }}" class="font-medium underline underline-offset-4">Clear filters</a>
            <span class="text-xs text-slate-600 sm:ml-auto">Enter a custom action or leave blank for read and write.</span>
        </div>
    </form>
    <div class="mt-7 flex flex-wrap items-center justify-between gap-3 text-sm">
        <p class="font-semibold">{{ $members->total() }} {{ Str::plural('person', $members->total()) }} &middot; {{ $resources->total() }} {{ Str::plural('resource', $resources->total()) }}</p>
        @if ($resources->hasPages())
            <nav aria-label="Resource pages" class="flex items-center gap-3">
                @if ($resources->previousPageUrl())
                    <a href="{{ $resources->previousPageUrl() }}" class="font-semibold text-teal-900 underline">Previous resources</a>
                @endif
                <span>{{ $resources->currentPage() }} / {{ $resources->lastPage() }}</span>
                @if ($resources->nextPageUrl())
                    <a href="{{ $resources->nextPageUrl() }}" class="font-semibold text-teal-900 underline">Next resources</a>
                @endif
            </nav>
        @endif
    </div>
    @if ($resources->isEmpty() || $members->isEmpty())
        <p class="mt-4 rounded-xl border border-stone-200 bg-white p-8 text-center text-slate-600">{{ $resources->isEmpty() ? 'No resources to show.' : 'No people match these filters.' }}</p>
    @else
        <div class="mt-4 overflow-x-auto rounded-2xl border border-stone-200 bg-white shadow-sm" tabindex="0" role="region" aria-label="Permissions by person and resource">
            <table class="w-full border-collapse text-left text-sm">
                <caption class="sr-only">Effective permissions for {{ $organization->name }}</caption>
                <thead class="bg-slate-950 text-white">
                    <tr>
                        <th scope="col" class="sticky left-0 z-10 w-44 min-w-32 bg-slate-950 p-4">Person / role</th>
                        @foreach ($resources as $resource)
                            <th scope="col" class="min-w-56 border-l border-slate-700 p-4 align-top">
                                <span class="block max-w-60 break-words">{{ $resource->name }}</span>
                                <a href="{{ route('playground.policies.index', [$organization, $resource]) }}" class="mt-1 inline-block text-xs font-medium text-teal-200 underline underline-offset-4">Policies &middot; #{{ $resource->id }}</a>
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-stone-200">
                    @foreach ($members as $member)
                        <tr class="align-top hover:bg-stone-50">
                            <th scope="row" class="sticky left-0 border-r border-stone-200 bg-white p-4">
                                <span class="block max-w-40 break-words font-semibold">{{ $member->name }}</span>
                                <span class="mt-1 block text-xs font-normal text-slate-600">{{ str($member->role->value)->headline() }} &middot; #{{ $member->user_id }}</span>
                                @foreach ($assignedRoles->get($member->id, []) as $assignment)
                                    <span class="mt-2 block max-w-40 break-words rounded bg-teal-50 px-2 py-1 text-xs font-medium text-teal-900">{{ $customRoles[$assignment->team_id] }}</span>
                                @endforeach
                            </th>
                            @foreach ($resources as $resource)
                                <td class="border-l border-stone-200 px-4 py-2">
                                    @foreach ($rows[$member->id][$resource->id] as $action => $cell)
                                        <details class="border-b border-stone-100 py-2 last:border-0">
                                            <summary class="cursor-pointer">
                                                <span class="inline-block max-w-48 break-all font-medium">{{ ucfirst($action) }}</span>
                                                <span @class(['ml-1 inline-block rounded px-2 py-0.5 text-xs font-semibold',
                                                    'bg-teal-100 text-teal-950' => $cell['allowed'],
                                                    'bg-rose-100 text-rose-950' => !$cell['allowed'] && $cell['effect'],
                                                    'bg-stone-100 text-slate-700' => !$cell['allowed'] && !$cell['effect'],
                                                ])>{{ $cell['allowed'] ? 'Allowed' : 'Denied' }}</span>
                                                <span class="mt-1 block text-xs text-slate-600">{{ $cell['duty_conflicts'] ? 'Separation of duties #'.implode(', #', $cell['duty_conflicts']) : match ($cell['effect']) {
                                                    \App\Enums\PolicyEffect::Deny => 'Explicit deny',
                                                    \App\Enums\PolicyEffect::Allow => $cell['temporary'] ? 'Role + temporary grant' : 'Role policy',
                                                    null => $cell['temporary'] ? 'Temporary grant' : ($cell['custom_roles'] ? 'Custom role grant' : ($cell['teams'] ? 'Team grant' : 'No matching grant')),
                                                } }}</span>
                                                @foreach ($cell['custom_roles'] as $role)
                                                    <span class="mt-1 block break-words text-xs font-medium text-teal-900">{{ $cell['allowed'] ? 'Inherited from custom role' : 'Blocked custom role' }} {{ $role['name'] }} #{{ $role['id'] }}</span>
                                                @endforeach
                                                @foreach ($cell['teams'] as $team)
                                                    <span class="mt-1 block break-words text-xs font-medium text-indigo-800">{{ $cell['allowed'] ? 'Inherited from' : 'Blocked team grant from' }} {{ $team['name'] }} #{{ $team['id'] }}</span>
                                                @endforeach
                                                @if ($cell['expires_at'])
                                                    <span class="mt-1 block text-xs font-medium text-amber-900">
                                                        {{ $cell['temporary'] ? ($cell['allowed'] ? 'Grant expires' : 'Blocked grant expires') : 'Grant expired' }} {{ $cell['expires_at']->utc()->toDateTimeString() }}
                                                    </span>
                                                @endif
                                            </summary>
                                            <div class="mt-2 max-w-xs space-y-2 rounded-lg bg-stone-100 p-3 text-xs leading-5 text-slate-700">
                                                @if ($cell['duty_conflicts'])
                                                    <p>Both actions are blocked while conflicting grants overlap.</p>
                                                @endif
                                                @if ($cell['effect'] === \App\Enums\PolicyEffect::Deny)
                                                    <p>Explicit denial overrides all grants.</p>
                                                @endif
                                                @forelse ($cell['rules'] as $rule)
                                                    @php($policy = $rule['policy'])
                                                    <p>
                                                        <strong>#{{ $policy->id }} {{ ucfirst($policy->effect->value) }}</strong>
                                                        {{ $rule['mismatch'] ? 'Skipped because '.$rule['mismatch'].'.' : 'Matches this role.' }}
                                                        @if ($policy->owner_only) Resource owner only. @endif
                                                        @if ($policy->starts_at) <span class="block">Starts {{ $policy->starts_at->utc()->toDateTimeString() }}</span> @endif
                                                        @if ($policy->ends_at) <span class="block">Ends {{ $policy->ends_at->utc()->toDateTimeString() }}</span> @endif
                                                    </p>
                                                @empty
                                                    <p>No role policy for this action.</p>
                                                @endforelse
                                                @if ($cell['temporary'])
                                                    <p>The temporary grant belongs to this person only.</p>
                                                @endif
                                            </div>
                                        </details>
                                    @endforeach
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <div class="mt-5">{{ $members->links() }}</div>
@endsection
