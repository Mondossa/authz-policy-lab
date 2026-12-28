@extends('playground-layout')
@section('title', 'Security and risk')
@section('content')
    @php
        $matrix = Gate::allows('manageCatalog', $organization);
        $reviews = Gate::allows('viewCertifications', $organization);
        $descriptions = [
            'access' => 'Active permissions with multiple grant sources, viewer or auditor write access, and members with write access to every resource when there are at least three.',
            'duties' => 'Each finding is one person with both grants in a protected pair. Both actions are blocked while the grants overlap.',
            'activity' => 'In the last 24 hours, three or more changes to one policy or three or more rejections for the same person, resource and action. Check the circumstances before taking action.',
            'overdue' => 'Campaigns due before today (UTC) with pending or flagged permissions. Completed campaigns are excluded.',
        ];
        $badges = [
            'access' => 'bg-amber-100 text-amber-950',
            'duties' => 'bg-indigo-100 text-indigo-950',
            'activity' => 'bg-rose-100 text-rose-950',
            'overdue' => 'bg-orange-100 text-orange-950',
        ];
    @endphp
    <a class="text-sm font-medium text-teal-900 underline underline-offset-4" href="{{ route('playground.organization', $organization) }}">{{ $organization->name }}</a>
    <header id="overview" class="mt-5 rounded-2xl bg-slate-950 p-5 text-white sm:p-7">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <h1 class="text-3xl font-semibold tracking-tight">Security and risk</h1>
            <a class="rounded-md border border-slate-500 px-4 py-2 text-sm font-semibold hover:bg-slate-800" href="{{ route('playground.security', $organization) }}">Refresh findings</a>
        </div>
        <p class="mt-2 text-sm text-slate-300">As of {{ $asOf->toDateTimeString() }} UTC · {{ app()->environment() }} environment</p>
        <nav aria-label="Findings by category" class="mt-6 grid grid-cols-2 gap-3 md:grid-cols-4">
            @foreach ($categories as $key => $name)
                <a href="#{{ $key }}" class="rounded-xl bg-white p-4 text-slate-950 hover:bg-teal-50">
                    <span class="block text-3xl font-semibold tabular-nums">{{ $totals[$key] }}</span>
                    <span class="mt-2 block text-sm font-medium">{{ $name }}</span>
                </a>
            @endforeach
        </nav>
        <p class="mt-5 text-sm text-slate-300">These checks highlight access and activity for investigation. They do not change permissions or establish misconduct.</p>
    </header>
    @foreach ($sections as $key => $section)
        <section id="{{ $key }}" aria-labelledby="{{ $key }}-title" class="mt-7 scroll-mt-4 rounded-2xl border border-stone-200 bg-white p-5 sm:p-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 id="{{ $key }}-title" class="flex items-center gap-3 text-xl font-semibold tracking-tight">
                    {{ $categories[$key] }}
                    <span class="rounded-full px-3 py-1 text-sm tabular-nums {{ $badges[$key] }}">{{ $section->total() }}</span>
                </h2>
                @if ($key === 'duties')
                    <a href="{{ route('playground.duties.index', $organization) }}" class="text-sm font-semibold text-teal-900 underline">Inspect rules</a>
                @elseif ($key === 'activity')
                    <a href="{{ route('playground.audit.index', $organization) }}" class="text-sm font-semibold text-teal-900 underline">Audit dashboard</a>
                @elseif ($key === 'overdue' && $reviews)
                    <a href="{{ route('playground.reviews.index', $organization) }}" class="text-sm font-semibold text-teal-900 underline">All campaigns</a>
                @endif
            </div>
            <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">{{ $descriptions[$key] }}</p>
            <ul class="mt-4 divide-y divide-stone-200 border-t border-stone-200">
                @forelse ($section as $finding)
                    <li class="flex flex-wrap items-center justify-between gap-4 py-4">
                        <div class="min-w-0 break-words text-sm">
                            <h3 class="font-semibold">{{ $finding['title'] }}</h3>
                            <p class="mt-1">{{ $finding['detail'] }}</p>
                            <p class="mt-1 text-slate-600">{{ $finding['evidence'] }}</p>
                        </div>
                        @if ($key === 'access' && $matrix)
                            <a class="text-sm font-semibold text-teal-900 underline" href="{{ route('playground.permissions.index', [$organization, 'resource_id' => $finding['resource'] ?? null, 'action' => $finding['action']]) }}">Inspect permissions</a>
                        @elseif ($key === 'overdue' && $reviews)
                            <a class="text-sm font-semibold text-teal-900 underline" href="{{ route('playground.reviews.show', [$organization, $finding['campaign']]) }}">View campaign</a>
                        @elseif ($key === 'activity' && empty($finding['history']) && $reviews)
                            <a class="text-sm font-semibold text-teal-900 underline" href="{{ route('playground.access.index', $organization) }}">Review requests</a>
                        @endif
                    </li>
                @empty
                    <li class="pt-4 text-sm font-medium text-slate-600">{{ $section->total() ? 'No results on this page.' : 'No matching findings.' }}</li>
                @endforelse
            </ul>
            {{ $section->links() }}
        </section>
    @endforeach
    <a class="mt-6 inline-block text-sm font-semibold text-teal-900 underline" href="#overview">Back to overview</a>
@endsection
