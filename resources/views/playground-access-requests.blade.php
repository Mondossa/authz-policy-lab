@extends('playground-layout')

@section('title', 'Access requests')

@section('content')
    <a href="{{ route('playground.organization', $organization) }}" class="text-sm text-slate-600 underline underline-offset-4">{{ $organization->name }}</a>
    <div class="mt-5 flex flex-wrap items-center gap-4">
        <h1 class="text-4xl font-semibold tracking-tight">Access requests</h1>
        <span class="rounded-full bg-amber-100 px-3 py-1 text-sm font-semibold text-amber-950">{{ $pending }} pending</span>
    </div>
    <p class="mt-3 text-slate-600">
        @can('requestAccess', $organization)
            Open a resource to request a denied permission. Only your requests appear here.
        @elsecan('reviewAccess', $organization)
            Review pending requests first. Approval grants only the requested permission for the duration shown.
        @else
            Review all requests and decisions in this organization.
        @endcan
        Explicit denials always take precedence. All times are UTC.
    </p>
    @if (session('access-status'))
        <p role="status" class="mt-5 rounded-lg bg-teal-100 px-4 py-3 text-teal-950">{{ session('access-status') }}</p>
    @endif
    @if ($errors->any())
        <p role="alert" class="mt-5 rounded-lg bg-rose-100 px-4 py-3 text-rose-950">{{ $errors->first() }}</p>
    @endif
    <ol class="mt-8 grid gap-5">
        @forelse ($requests as $item)
            <li class="rounded-2xl border border-stone-200 bg-white p-6 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Request #{{ $item->id }} &middot; Resource #{{ $item->resource_id }}</p>
                        <h2 class="mt-2 break-words text-xl font-semibold">{{ ucfirst($item->action) }} &middot; {{ $item->resource_name }}</h2>
                    </div>
                    <span @class(['rounded-full px-3 py-1 text-sm font-semibold', match ($item->status()) {
                        'Pending' => 'bg-amber-100 text-amber-950',
                        'Approved' => 'bg-teal-100 text-teal-950',
                        'Rejected' => 'bg-rose-100 text-rose-950',
                        default => 'bg-stone-100 text-slate-700',
                    }])>{{ $item->status() }}</span>
                </div>
                <div class="mt-4 space-y-2 break-words text-sm text-slate-700">
                    <p><strong>{{ $item->requester?->name ?? 'Former user' }}</strong> (#{{ $item->user_id }}) requested {{ $item->hours }} {{ Str::plural('hour', $item->hours) }} on {{ $item->created_at->utc()->toDateTimeString() }}</p>
                    <p class="whitespace-pre-wrap rounded-lg bg-stone-50 p-3">{{ $item->justification }}</p>
                    @if ($item->decision)
                        <p><strong>{{ ucfirst($item->decision) }}</strong> by {{ $item->reviewer?->name ?? 'Former user' }} (#{{ $item->reviewer_id }}) on {{ $item->decided_at->utc()->toDateTimeString() }}</p>
                        @if ($item->review_note)
                            <p class="whitespace-pre-wrap">Review note &middot; {{ $item->review_note }}</p>
                        @endif
                    @endif
                    @if ($item->expires_at)
                        <p>{{ $item->cancelled_at ? 'Scheduled expiry' : ($item->expires_at->isFuture() ? 'Expires' : 'Expired') }} &middot; {{ $item->expires_at->utc()->toDateTimeString() }}</p>
                    @endif
                    @if ($item->cancelled_at)
                        <p>{{ $item->cancellation_reason }} &middot; {{ $item->cancelled_at->utc()->toDateTimeString() }}</p>
                    @endif
                </div>
                @if ($canReview && $item->status() === 'Pending')
                    <form method="POST" action="{{ route('playground.access.approve', [$organization, $item]) }}" class="mt-5 border-t border-stone-200 pt-4">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
                        <label class="grid gap-2 text-sm font-medium">Review note (optional, visible to the requester)
                            <textarea name="review_note" rows="2" maxlength="1000" class="rounded-md border border-slate-300 px-3 py-2"></textarea>
                        </label>
                        <div class="mt-4 flex flex-wrap gap-3 text-sm font-semibold">
                            <button class="rounded-md bg-teal-800 px-4 py-2.5 text-white hover:bg-teal-900">Approve for {{ $item->hours }} {{ Str::plural('hour', $item->hours) }}</button>
                            <button formaction="{{ route('playground.access.reject', [$organization, $item]) }}" class="rounded-md border border-rose-300 px-4 py-2.5 text-rose-900 hover:bg-rose-50">Reject request</button>
                        </div>
                    </form>
                @endif
            </li>
        @empty
            <li class="rounded-lg border border-stone-200 bg-white p-6 text-slate-600">No access requests yet.</li>
        @endforelse
    </ol>
    <div class="mt-6">{{ $requests->links() }}</div>
@endsection
