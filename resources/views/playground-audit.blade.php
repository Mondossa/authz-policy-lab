@extends('playground-layout')

@section('title', 'Audit dashboard')

@section('content')
    <nav aria-label="Breadcrumb" class="mb-6 flex flex-wrap gap-2 text-sm text-slate-600">
        <a href="{{ route('playground.index') }}" class="underline underline-offset-4">Organizations</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('playground.organization', $organization) }}" class="underline underline-offset-4">{{ $organization->name }}</a>
    </nav>

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-4xl font-semibold tracking-tight">Audit dashboard</h1>
            <p class="mt-2 text-slate-600">{{ $organization->name }}</p>
            @can('viewAccessRequests', $organization)
                <a class="mt-3 inline-block font-semibold text-teal-900 underline underline-offset-4" href="{{ route('playground.access.index', $organization) }}">Access request history</a>
            @endcan
        </div>
        <form method="POST" action="{{ route('playground.audit-exports.store', $organization) }}">
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
            <button class="rounded-md bg-teal-800 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-900">Request audit export</button>
        </form>
    </div>

    @if (session('audit-status'))
        <p role="status" class="mt-6 rounded-lg border border-teal-300 bg-teal-50 px-4 py-3 text-teal-900">{{ session('audit-status') }}</p>
    @endif
    @error('idempotency_key')
        <p role="alert" class="mt-6 rounded-lg border border-rose-300 bg-rose-50 px-4 py-3 text-rose-900">{{ $message }}</p>
    @enderror

    <div class="mt-8 grid gap-8 lg:grid-cols-[2fr_1fr]">
        <section aria-labelledby="policy-history">
            <h2 id="policy-history" class="mb-4 text-xl font-semibold">Policy changes</h2>
            <ol class="divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
                @forelse ($events as $event)
                    @php
                        $details = $event->policy_change ?? $currentPolicies->get($event->subject_id)?->auditDetails();
                        $description = match (str($event->action)->afterLast('.')->toString()) {
                            'store' => 'Policy added',
                            'update' => 'Policy updated',
                            'destroy' => 'Policy deleted',
                            'restore' => 'Policy restored from version #'.$details['restored_from'],
                        };
                    @endphp
                    <li class="p-4 sm:p-5">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <h3 class="font-semibold">{{ $description }}</h3>
                            <time datetime="{{ $event->recorded_at }}" class="text-xs text-slate-600">{{ str_replace(['T', 'Z'], [' ', ' UTC'], $event->recorded_at) }}</time>
                        </div>
                        <p class="mt-1 text-sm text-slate-600">{{ str($event->actor_role)->headline() }} · Policy #{{ $event->subject_id }}</p>
                        @if ($details)
                            <p class="mt-2 text-sm text-slate-800">
                                @if ($event->policy_change === null)
                                    <span class="font-semibold">Current policy:</span>
                                @endif
                                {{ ucfirst($details['effect']) }} <code>{{ $details['action'] }}</code> for {{ str($details['role'])->headline() }}
                                on {{ $resourceNames->get($details['resource_id'], 'resource #'.$details['resource_id']) }}{{ $details['conditional'] ? ', subject to conditions' : '' }}.
                            </p>
                        @else
                            <p class="mt-2 text-sm text-slate-600">This earlier entry recorded the change type and policy ID.</p>
                        @endif
                    </li>
                @empty
                    <li class="p-5 text-sm text-slate-600">No policy changes have been recorded for this organization.</li>
                @endforelse
            </ol>
            <div class="mt-5">{{ $events->links() }}</div>
        </section>

        <section aria-labelledby="audit-exports">
            <div class="mb-4 flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="audit-exports" class="text-xl font-semibold">Audit exports</h2>
                <a href="{{ route('playground.audit.index', $organization) }}" class="text-sm font-medium text-teal-800 underline underline-offset-4">Refresh status</a>
            </div>
            <ul class="divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
                @forelse ($exports as $export)
                    <li class="space-y-1 p-4">
                        <div class="flex flex-wrap justify-between gap-2">
                            <p class="font-medium">Export #{{ $export->id }}</p>
                            @if ($export->ready_at)
                                <a href="{{ route('playground.audit-exports.show', [$organization, $export]) }}" class="text-sm font-semibold text-teal-800 underline underline-offset-4">Download NDJSON</a>
                            @elseif ($export->failed_at)
                                <span class="text-sm text-rose-800">Failed</span>
                            @else
                                <span class="text-sm text-slate-600">Pending</span>
                            @endif
                        </div>
                        <p class="text-xs text-slate-600">Snapshot through audit entry {{ $export->through_sequence }}</p>
                    </li>
                @empty
                    <li class="p-4 text-sm text-slate-600">No audit exports requested yet.</li>
                @endforelse
            </ul>
            <div class="mt-5">{{ $exports->links() }}</div>
        </section>
    </div>
@endsection
