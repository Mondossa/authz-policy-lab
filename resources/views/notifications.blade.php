@extends('playground-layout')

@section('title', 'Notifications')

@section('content')
    <a href="{{ route('playground.index') }}" class="text-sm font-medium text-teal-900 underline underline-offset-4">Back to organizations</a>
    <div class="mt-5 flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-3xl font-semibold tracking-tight sm:text-4xl">Notifications</h1>
        <p data-connection class="text-sm text-slate-600" role="status">Connecting to live updates…</p>
    </div>
    <p class="mt-2 text-slate-600">Invitations and updates from your organizations. All times are UTC.</p>
    <div data-inbox class="mt-7">
        <ol class="divide-y divide-stone-200 overflow-hidden rounded-2xl border border-stone-200 bg-white shadow-sm">
            @forelse ($items as $item)
                <li @class(['flex flex-wrap items-center justify-between gap-4 p-5 sm:p-6', 'bg-teal-50/60' => !$item->read_at])>
                    <div class="min-w-0 flex-1 basis-64">
                        <div class="flex flex-wrap items-center gap-2 text-xs font-semibold">
                            @unless ($item->read_at)
                                <span class="rounded-full bg-teal-800 px-2 py-1 text-white">Unread</span>
                            @endunless
                            <span class="break-words text-slate-700">{{ $item->organization }}</span>
                            <time class="font-normal text-slate-500">{{ $item->available_at }}</time>
                        </div>
                        <p class="mt-2 break-words text-base font-semibold text-slate-950">{{ $item->message }}</p>
                        @if ($item->kind === 'invitation')
                            <p class="mt-2 text-sm text-slate-600">Use the signed link in your invitation email to join.</p>
                        @else
                            <a class="mt-2 inline-block text-sm font-semibold text-teal-900 underline underline-offset-4"
                               href="{{ route($item->access_request_id ? 'playground.access.index' : 'playground.organization', $item->organization_id) }}">
                                {{ $item->access_request_id ? 'View access requests' : 'Open organization' }}
                            </a>
                        @endif
                    </div>
                    @unless ($item->read_at)
                        <form method="POST" action="{{ route('notifications.read', $item->id) }}">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ $item->read_key }}">
                            <button class="rounded-md border border-stone-300 bg-white px-3 py-2 text-sm font-medium hover:border-teal-700">Mark as read</button>
                        </form>
                    @endunless
                </li>
            @empty
                <li class="px-6 py-14 text-center text-slate-600">No notifications yet.</li>
            @endforelse
        </ol>
        <div class="mt-5">{{ $items->links() }}</div>
    </div>
@endsection
