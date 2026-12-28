@extends('playground-layout')
@section('title', 'Access reviews')
@section('content')
    <nav class="flex flex-wrap gap-3 text-sm text-teal-900">
        <a class="underline" href="{{ route('playground.organization', $organization) }}">{{ $organization->name }}</a>
        @isset($campaign)
            / <a class="underline" href="{{ route('playground.reviews.index', $organization) }}">Access reviews</a>
        @endisset
    </nav>
    @if (session('review-status') || $errors->any())
        <p role="status" class="mt-4 rounded-lg border bg-white p-4">{{ $errors->first() ?: session('review-status') }}</p>
    @endif
    @if (isset($campaigns))
        <h1 class="mt-5 text-4xl font-semibold tracking-tight">Access reviews</h1>
        <p class="mt-2 text-slate-600">Review effective resource permissions at the time each campaign starts. Flagged items stay open until resolved.</p>
        @can('reviewAccess', $organization)
            <form method="POST" action="{{ route('playground.reviews.store', $organization) }}" class="my-7 grid items-end gap-4 rounded-2xl bg-slate-950 p-6 text-white md:grid-cols-3">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
                <label class="grid gap-2 text-sm">Campaign name
                    <input class="min-w-0 rounded-md bg-white p-3 text-slate-950" name="name" required maxlength="120" value="{{ old('name') }}" placeholder="Quarterly access review">
                </label>
                <label class="grid gap-2 text-sm">Review by
                    <input class="min-w-0 rounded-md bg-white p-3 text-slate-950" type="date" name="due_on" min="{{ today()->toDateString() }}" value="{{ old('due_on', today()->addWeeks(2)->toDateString()) }}" required>
                </label>
                <button class="rounded-md bg-teal-700 p-3 text-sm font-semibold hover:bg-teal-600">Start campaign</button>
            </form>
        @endcan
        <h2 class="my-5 text-xl font-semibold">Campaigns</h2>
        @forelse ($campaigns as $entry)
            <a href="{{ route('playground.reviews.show', [$organization, $entry->id]) }}" class="mb-3 flex flex-wrap items-center justify-between gap-4 rounded-xl border border-stone-200 bg-white p-5 hover:border-teal-700">
                <span><strong class="break-words text-teal-900 underline">{{ $entry->name }}</strong>
                    <span class="mt-1 block text-sm text-slate-600">Due {{ $entry->due_on }} · {{ $entry->creator }}</span>
                </span>
                <span class="text-sm font-medium">{{ $entry->total - $entry->remaining }} / {{ $entry->total }} resolved ·
                    {{ $entry->remaining ? ($entry->due_on < today()->toDateString() ? 'Overdue' : 'In review') : ($entry->changed ? 'Closed with changes' : 'Certified') }}
                </span>
            </a>
        @empty
            <p>No campaigns yet.</p>
        @endforelse
        {{ $campaigns->links() }}
    @else
        <header class="my-6 rounded-2xl bg-slate-950 p-6 text-white">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <h1 class="break-words text-3xl font-semibold">{{ $campaign->name }}</h1>
                <a class="rounded-md bg-white px-4 py-2 text-sm font-semibold text-teal-900" href="{{ route('playground.reviews.report', [$organization, $campaign->id]) }}">Download JSON report</a>
            </div>
            <p class="my-4 text-sm text-slate-200">Started by {{ $campaign->creator }} on {{ $campaign->created_at }} UTC · Due {{ $campaign->due_on }}</p>
            <progress aria-label="Resolved permissions" class="w-full accent-teal-400" max="{{ $campaign->total }}" value="{{ $campaign->total - $campaign->remaining }}"></progress>
            <p class="mt-2 font-medium">{{ $state }} · {{ $campaign->remaining }} of {{ $campaign->total }} open</p>
            @if ($campaign->changed)
                <p class="mt-2 text-sm">{{ $campaign->changed }} changed since capture. Start a new campaign to review current access.</p>
            @endif
        </header>
        <h2 class="mb-3 text-xl font-semibold">Permission snapshot</h2>
        @php($canReview = Gate::allows('reviewAccess', $organization))
        @foreach ($items as $row)
            <article class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-stone-200 bg-white p-4 text-sm">
                <div>
                    <h3 class="font-semibold">#{{ $row->id }} · {{ $row->person }} (user #{{ $row->user_id }}) · {{ str($row->role)->headline() }}</h3>
                    <p class="mt-1">{{ $row->action }} · {{ $row->resource_name }} #{{ $row->resource_id }}</p>
                    @foreach ($row->sources['custom_roles'] ?? [] as $role)
                        <p class="text-teal-800">Custom role · {{ $role['name'] }} · grant #{{ $role['grant_id'] }}</p>
                    @endforeach
                    @foreach ($row->sources['teams'] ?? [] as $team)
                        <p class="text-indigo-800">Inherited from {{ $team['name'] }} · grant #{{ $team['grant_id'] }}</p>
                    @endforeach
                    @foreach ($row->sources['policies'] as $grant)
                        <p class="text-slate-600">Role policy #{{ $grant['id'] }} {{ $grant['ends_at'] ? 'until '.$grant['ends_at'] : '' }}</p>
                    @endforeach
                    @if ($row->sources['temporary_until'])
                        <p class="text-slate-600">Temporary until {{ $row->sources['temporary_until'] }}</p>
                    @endif
                </div>
                <div class="flex items-center gap-4">
                    <span class="rounded-full bg-stone-100 px-3 py-1 font-medium">{{ ucfirst($row->status) }}</span>
                    @if ($canReview)
                        @if (in_array($row->status, ['pending', 'flag']))
                            <a class="font-semibold text-teal-900 underline" href="{{ route('playground.reviews.preview', [$organization, $campaign->id, $row->id]) }}">Review impact</a>
                        @endif
                    @endif
                </div>
            </article>
        @endforeach
        {{ $items->links() }}
        <h2 class="mt-8 text-xl font-semibold">Decision history</h2>
        @forelse ($events as $event)
            <article class="my-4 border-l-2 border-teal-700 pl-4 text-sm">
                <strong>Permission #{{ $event->item_id }} · {{ ucfirst($event->decision) }}</strong>
                <p class="text-slate-600">{{ $event->reviewer }} (user #{{ $event->reviewer_id }}) · {{ $event->created_at }} UTC</p>
                <p class="mt-2 whitespace-pre-wrap break-words">{{ $event->justification }}</p>
            </article>
        @empty
            <p class="mt-3 text-slate-600">No decisions recorded.</p>
        @endforelse
        {{ $events->links() }}
    @endif
@endsection
