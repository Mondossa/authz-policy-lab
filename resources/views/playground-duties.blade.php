@extends('playground-layout')
@section('title', 'Separation of duties')
@section('content')
    <a class="text-sm text-teal-900 underline" href="{{ route('playground.organization', $organization) }}">{{ $organization->name }}</a>
    <h1 class="mt-5 text-3xl font-semibold tracking-tight">Separation of duties</h1>
    <p class="mt-2 max-w-3xl text-slate-600">Keep two actions on the same resource in different hands. New conflicting grants are rejected. If scheduled grants overlap, both actions are blocked until the conflict clears.</p>
    @if ($errors->any() || session('duty-status'))
        <p role="status" class="my-4 rounded-lg border bg-white p-4">{{ $errors->first() ?: session('duty-status') }}</p>
    @endif
    @isset($preview)
        <section class="my-6 rounded-xl border border-stone-200 bg-white p-6">
            <h2 class="text-xl font-semibold">{{ $resource->name }} · {{ $first }} / {{ $second }}</h2>
            <p class="my-3 break-words">{{ $reason }}</p>
            @if ($affected)
                <p class="font-semibold text-rose-900">Resolve existing conflicts before activation</p>
                <ul class="my-3 list-inside list-disc">
                    @foreach ($affected as $person)
                        <li>{{ $person }}</li>
                    @endforeach
                </ul>
                <a class="text-teal-900 underline" href="{{ route('playground.permissions.index', [$organization, 'resource_id' => $resource->id]) }}">View permission matrix</a>
            @else
                <p>No current conflicts. Activation will protect this pair for all roles.</p>
                <form method="POST" action="{{ route('playground.duties.store', $organization) }}" class="mt-4">
                    @csrf
                    <input type="hidden" name="resource_id" value="{{ $resource->id }}">
                    <input type="hidden" name="first_action" value="{{ $first }}">
                    <input type="hidden" name="second_action" value="{{ $second }}">
                    <input type="hidden" name="reason" value="{{ $reason }}">
                    <input type="hidden" name="preview" value="{{ $preview }}">
                    <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
                    <button class="rounded-lg bg-teal-800 px-4 py-3 font-semibold text-white">Activate rule</button>
                </form>
            @endif
        </section>
        <a href="{{ route('playground.duties.index', $organization) }}" class="text-teal-900 underline">Back to rules</a>
    @else
        @php($owner = Gate::allows('reviewAccess', $organization))
        @if ($owner && $resources->isNotEmpty())
            <form method="POST" action="{{ route('playground.duties.preview', $organization) }}" class="my-6 grid gap-4 rounded-2xl bg-slate-950 p-6 text-sm text-white md:grid-cols-3">
                @csrf
                <label class="grid gap-2">Resource
                    <select name="resource_id" class="min-w-0 rounded-md bg-white p-3 text-slate-950" required>
                        @foreach ($resources as $id => $name)
                            <option value="{{ $id }}" @selected(old('resource_id') == $id)>{{ $name }} #{{ $id }}</option>
                        @endforeach
                    </select>
                </label>
                @foreach (['first_action' => 'create', 'second_action' => 'approve'] as $key => $example)
                    <label class="grid gap-2">{{ str($key)->headline() }}
                        <input required name="{{ $key }}" value="{{ old($key) }}" placeholder="{{ $example }}" maxlength="100" class="min-w-0 rounded-md bg-white p-3 text-slate-950">
                    </label>
                @endforeach
                <label class="grid gap-2 md:col-span-2">Why separate these actions?
                    <input required name="reason" value="{{ old('reason') }}" maxlength="500" class="min-w-0 rounded-md bg-white p-3 text-slate-950" placeholder="Payments require independent approval">
                </label>
                <button class="self-end rounded-md bg-teal-700 p-3 font-semibold hover:bg-teal-600">Preview conflicts</button>
            </form>
        @endif
        @if ($conflicts)
            <section class="my-5 rounded-xl bg-rose-50 p-5 text-rose-950">
                <h2 class="font-semibold">Blocked conflicts</h2>
                @foreach ($conflicts as $conflict)
                    <p>{{ $conflict }}</p>
                @endforeach
            </section>
        @endif
        <h2 class="my-5 text-xl font-semibold">Active rules · {{ $rules->count() }}</h2>
        @forelse ($rules as $rule)
            <article class="mb-4 rounded-xl border border-stone-200 bg-white p-5">
                <h3 class="break-words font-semibold">#{{ $rule->id }} · {{ $resources[$rule->resource_id] ?? 'Deleted resource' }} · {{ $rule->first_action }} / {{ $rule->second_action }}</h3>
                <p class="my-2 break-words text-sm">{{ $rule->reason }}</p>
                <p class="text-xs text-slate-600">Created by user #{{ $rule->creator_id }} · {{ $rule->created_at }} UTC</p>
                @if ($owner)
                    <details class="mt-4 text-sm">
                        <summary class="cursor-pointer font-semibold text-rose-900">Remove rule</summary>
                        <form method="POST" action="{{ route('playground.duties.destroy', [$organization, $rule->id]) }}" class="mt-3 grid justify-items-start gap-3">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
                            <label><input type="checkbox" required name="confirm_remove" value="1"> I understand both actions may become available immediately.</label>
                            <button class="rounded-md bg-rose-800 px-4 py-2 font-semibold text-white">Confirm removal</button>
                        </form>
                    </details>
                @endif
            </article>
        @empty
            <p>No protected pairs yet. Create a resource first, then choose two actions to separate.</p>
        @endforelse
    @endisset
@endsection
