@extends('playground-layout')

@section('title', 'Manage members')

@section('content')
    <nav aria-label="Breadcrumb" class="mb-6 flex flex-wrap gap-2 text-sm text-slate-600">
        <a href="{{ route('playground.index') }}" class="underline underline-offset-4">Organizations</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('playground.organization', $organization) }}" class="underline underline-offset-4">{{ $organization->name }}</a>
    </nav>
    <h1 class="text-4xl font-semibold tracking-tight">Manage members</h1>
    <p class="mt-2 text-slate-600">{{ $organization->name }}</p>

    @if (session('membership-status'))
        <p role="status" class="mt-5 rounded-lg border border-teal-300 bg-teal-50 px-4 py-3 text-teal-900">{{ session('membership-status') }}</p>
    @endif
    @if ($errors->any())
        <ul role="alert" class="mt-5 list-disc rounded-lg border border-rose-300 bg-rose-50 py-3 pl-8 pr-4 text-sm text-rose-900">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <div class="mt-8 grid items-start gap-8 lg:grid-cols-[1fr_2fr]">
        <section aria-labelledby="add-member" class="rounded-2xl border border-stone-200 bg-white p-6 shadow-sm">
            <h2 id="add-member" class="text-xl font-semibold">Add a member</h2>
            <p class="mt-2 text-sm text-slate-600">Invite someone by email with a seven-day link, or add an existing account immediately.</p>
            <form method="POST" action="{{ route('playground.memberships.store', $organization) }}" class="mt-5 space-y-4">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <label class="grid gap-2 text-sm font-medium">
                    Account email
                    <input name="email" type="email" value="{{ is_string(old('email')) ? old('email') : '' }}" maxlength="255" required class="w-full rounded-md border border-slate-300 px-3 py-2">
                </label>
                <label class="grid gap-2 text-sm font-medium">
                    Role
                    <select name="role" class="rounded-md border border-slate-300 bg-white px-3 py-2">
                        @foreach ($roles as $role)
                            <option value="{{ $role->value }}" @selected($role === \App\Enums\OrganizationRole::Member)>{{ str($role->value)->headline() }}</option>
                        @endforeach
                    </select>
                </label>
                <button formaction="{{ route('playground.memberships.invite', $organization) }}" class="rounded-md bg-teal-800 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-900">Invite by email</button>
                <button class="rounded-md border border-slate-300 px-4 py-2.5 text-sm font-semibold hover:bg-stone-50">Add member</button>
            </form>
            <h3 class="mt-8 border-t border-stone-200 pt-5 font-semibold">Pending invitations ({{ $invitations->total() }})</h3>
            @forelse ($invitations as $invite)
                <div class="mt-4 rounded-lg bg-stone-50 p-4 text-sm">
                    <p class="break-all font-medium">{{ $invite->email }}</p>
                    <p class="mt-1 text-slate-600">{{ str($invite->role->value)->headline() }} &middot; Expires {{ $invite->expires_at->diffForHumans() }}</p>
                    <form method="POST" action="{{ route('playground.memberships.revokeInvitation', [$organization, $invite]) }}" class="mt-3">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
                        <button class="font-semibold text-rose-900 hover:underline">Revoke invitation</button>
                    </form>
                </div>
            @empty
                <p class="mt-2 text-sm text-slate-600">No invitations awaiting a response.</p>
            @endforelse
            {{ $invitations->links() }}
        </section>

        <section aria-labelledby="organization-members">
            <h2 id="organization-members" class="mb-4 text-xl font-semibold">Organization members</h2>
            <ul class="space-y-3">
                @foreach ($memberships as $membership)
                    <li>
                        <details class="rounded-xl border border-stone-200 bg-white p-5">
                            <summary class="cursor-pointer">
                                <span class="font-semibold">{{ $membership->user?->name ?? 'Unavailable account' }}</span>
                                <span class="ml-2 rounded-md bg-stone-100 px-2 py-1 text-xs text-slate-700">{{ str($membership->role->value)->headline() }}</span>
                            </summary>
                            <p class="mt-2 break-all text-sm text-slate-600">{{ $membership->user?->email }}</p>
                            <form method="POST" action="{{ route('playground.memberships.update', [$organization, $membership]) }}" class="mt-5 flex flex-wrap items-end gap-3">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                                <label class="grid gap-2 text-sm font-medium">
                                    Role for {{ $membership->user?->name ?? 'this member' }}
                                    <select name="role" class="rounded-md border border-slate-300 bg-white px-3 py-2">
                                        @foreach ($roles as $role)
                                            <option value="{{ $role->value }}" @selected($membership->role === $role)>{{ str($role->value)->headline() }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <button class="rounded-md bg-teal-800 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-900">Save role</button>
                            </form>
                            <form method="POST" action="{{ route('playground.memberships.destroy', [$organization, $membership]) }}" class="mt-5 space-y-3 border-t border-stone-200 pt-4">
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                                <label class="flex items-start gap-2 text-sm">
                                    <input type="checkbox" name="confirm_revoke" value="1" required class="mt-1 accent-rose-800">
                                    Revoke this member’s access to the organization.
                                </label>
                                <button class="rounded-md border border-rose-300 px-3 py-2 text-sm font-semibold text-rose-900 hover:bg-rose-50">Revoke access</button>
                            </form>
                        </details>
                    </li>
                @endforeach
            </ul>
            <div class="mt-5">{{ $memberships->links() }}</div>
        </section>
    </div>
@endsection
