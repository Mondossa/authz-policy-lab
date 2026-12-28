@extends('playground-layout')
@section('title', $customRoles ? 'Custom roles' : 'Teams')
@section('content')
    @php($prefix = $customRoles ? 'playground.roles.' : 'playground.teams.')
    @php($label = $customRoles ? 'role' : 'team')
    <a class="text-sm text-teal-900 underline" href="{{ route('playground.organization', $organization) }}">{{ $organization->name }}</a>
    <header class="my-5 flex flex-wrap items-center justify-between gap-4">
        <h1 class="text-4xl font-semibold tracking-tight">{{ $customRoles ? 'Custom roles' : 'Teams' }}</h1>
        <div class="flex flex-wrap gap-4 text-sm font-semibold text-teal-900 underline">
            <a href="{{ route('playground.permissions.index', $organization) }}">Permission matrix</a>
            <a href="{{ route('playground.duties.index', $organization) }}">Separation of duties</a>
        </div>
    </header>
    <p class="mb-6 max-w-3xl text-slate-600">{{ $customRoles ? 'Custom roles grant resource permissions alongside a person’s built-in role. They never grant dashboard management rights.' : 'People inherit resource grants from every team they join.' }} Explicit denials and access review exclusions still apply. Changes that create conflicting duties are rejected.</p>
    @if ($errors->any() || session('team-status'))
        <p role="status" class="mb-5 rounded-lg border bg-white p-4 font-medium">{{ $errors->first() ?: session('team-status') }}</p>
    @endif
    <div class="grid items-start gap-6 lg:grid-cols-[16rem_minmax(0,1fr)]">
        <aside class="overflow-hidden rounded-2xl border border-stone-200 bg-white">
            <form method="POST" action="{{ route($prefix.'store', $organization) }}" class="grid gap-3 bg-slate-950 p-5 text-sm text-white">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
                <label class="grid gap-2 font-semibold">New {{ $label }}
                    <input class="min-w-0 rounded-md bg-white p-3 font-normal text-slate-950" name="name" value="{{ old('name') }}" maxlength="100" required placeholder="{{ $customRoles ? 'Invoice reviewer' : 'Finance' }}">
                </label>
                <button class="rounded-md bg-teal-700 p-3 font-semibold hover:bg-teal-600">Create {{ $label }}</button>
            </form>
            <nav aria-label="{{ ucfirst($label) }} list" class="grid max-h-96 gap-1 overflow-auto p-2 text-sm">
                @foreach ($teams as $option)
                    <a href="{{ route($prefix.'show', [$organization, $option->id]) }}" @class(['break-words rounded-md p-3 font-medium hover:bg-stone-100','bg-teal-50 text-teal-900' => $team->id === $option->id])>{{ $option->name }}</a>
                @endforeach
            </nav>
        </aside>
        @if ($team)
            <div class="grid min-w-0 gap-5">
                <div>
                    <h2 class="break-words text-2xl font-semibold">{{ $team->name }}</h2>
                    <p class="mt-1 text-sm text-slate-600">{{ $members->count() }} {{ Str::plural('person', $members->count()) }} · {{ $grants->count() }} {{ Str::plural('grant', $grants->count()) }}</p>
                </div>
                <section class="min-w-0 rounded-2xl border border-stone-200 bg-white p-5">
                    <h3 class="text-lg font-semibold">{{ $customRoles ? 'Assigned members' : 'People' }}</h3>
                    @if ($people->count() > $members->count())
                        <form method="POST" action="{{ route($prefix.'join', [$organization, $team->id]) }}" class="my-4 flex flex-wrap items-end gap-3 text-sm">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
                            <label class="grid min-w-0 flex-1 gap-2">Organization member
                                <select required name="membership_id" class="min-w-0 rounded-md border border-stone-300 p-3">
                                    <option value="">Select a person</option>
                                    @foreach ($people as $person)
                                        @unless ($members->has($person->id))
                                            <option value="{{ $person->id }}">{{ $person->name }} #{{ $person->user_id }} · {{ str($person->role->value)->headline() }}</option>
                                        @endunless
                                    @endforeach
                                </select>
                            </label>
                            <button class="rounded-md bg-teal-800 px-4 py-3 font-semibold text-white">{{ $customRoles ? 'Assign role' : 'Add person' }}</button>
                        </form>
                    @endif
                    @if ($members->isEmpty())
                        <p class="text-sm text-slate-600">No one inherits these grants yet.</p>
                    @endif
                    @foreach ($people as $person)
                        @if ($members->has($person->id))
                            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-stone-200 py-3 text-sm">
                                <span>{{ $person->name }} #{{ $person->user_id }} · {{ str($person->role->value)->headline() }}</span>
                                <form method="POST" action="{{ route($prefix.'leave', [$organization, $team->id, $members[$person->id]]) }}">
                                    @method('DELETE')
                                    @csrf
                                    <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
                                    <button class="font-semibold text-rose-900 underline" name="confirm_remove" value="1">{{ $customRoles ? 'Unassign role' : 'Remove from team' }}</button>
                                </form>
                            </div>
                        @endif
                    @endforeach
                </section>
                <section class="min-w-0 rounded-2xl border border-stone-200 bg-white p-5">
                    <h3 class="text-lg font-semibold">Resource permissions</h3>
                    @if ($resources->isNotEmpty())
                        <form method="POST" action="{{ route($prefix.'grant', [$organization, $team->id]) }}" class="my-4 grid items-end gap-3 text-sm md:grid-cols-3">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
                            <label class="grid min-w-0 gap-2">Resource
                                <select required name="resource_id" class="min-w-0 rounded-md border border-stone-300 p-3">
                                    <option value="">Choose resource</option>
                                    @foreach ($resources as $id => $name)
                                        <option value="{{ $id }}">{{ $name }} #{{ $id }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="grid min-w-0 gap-2">Action
                                <input list="team-actions" required maxlength="100" name="action" placeholder="read, write or custom" class="min-w-0 rounded-md border border-stone-300 p-3">
                            </label>
                            <datalist id="team-actions"><option value="read"></option><option value="write"></option></datalist>
                            <button class="rounded-md bg-teal-800 px-4 py-3 font-semibold text-white">Grant to {{ $label }}</button>
                        </form>
                    @else
                        <a href="{{ route('playground.resources.index', $organization) }}" class="text-sm underline">Create a resource first</a>
                    @endif
                    @forelse ($grants as $grant)
                        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-stone-200 py-3 text-sm">
                            <a href="{{ route('playground.permissions.index', [$organization, 'resource_id' => $grant->resource_id, 'action' => $grant->action]) }}" class="break-all font-semibold text-teal-900 underline">{{ $resources[$grant->resource_id] ?? 'Deleted resource' }} #{{ $grant->resource_id }} · {{ $grant->action }}</a>
                            <form method="POST" action="{{ route($prefix.'revoke', [$organization, $team->id, $grant->id]) }}">
                                @method('DELETE')
                                @csrf
                                <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
                                <button name="confirm_remove" value="1" class="font-semibold text-rose-900 underline">Revoke for {{ $label }}</button>
                            </form>
                        </div>
                    @empty
                        <p class="mt-3 text-sm text-slate-600">No permissions assigned.</p>
                    @endforelse
                </section>
                <details class="text-sm">
                    <summary class="cursor-pointer font-semibold text-rose-900">Delete {{ $label }}</summary>
                    <form method="POST" action="{{ route($prefix.'destroy', [$organization, $team->id]) }}" class="mt-4 grid justify-items-start gap-4">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
                        <label><input required type="checkbox" name="confirm_remove" value="1"> Remove this {{ $label }} and all its grants. People stay in the organization.</label>
                        <button class="rounded-md bg-rose-800 px-4 py-3 font-semibold text-white">Confirm deletion</button>
                    </form>
                </details>
            </div>
        @else
            <p class="rounded-xl border border-dashed border-stone-300 p-8 text-center text-slate-600">Create your first {{ $label }} to assign permissions to several people at once.</p>
        @endif
    </div>
@endsection
