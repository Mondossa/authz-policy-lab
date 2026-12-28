@extends('playground-layout')

@section('content')
    @if (isset($organization))
        <nav aria-label="Breadcrumb" class="mb-6 flex flex-wrap gap-2 text-sm text-slate-600">
            <a href="{{ route('playground.index') }}" class="underline underline-offset-4">Organizations</a>
            @isset($resource)
                <span aria-hidden="true">/</span>
                <a href="{{ route('playground.organization', $organization) }}" class="underline underline-offset-4">{{ $organization->name }}</a>
            @endisset
        </nav>
    @endif

    @if (isset($resource))
        <div class="flex flex-wrap items-start justify-between gap-5">
            <div>
                <h1 class="text-4xl font-semibold tracking-tight">{{ $resource->name }}</h1>
                <p class="mt-3 text-slate-600">Your organization role is {{ str($role->value)->headline() }}.</p>
            </div>
            @can('manageCatalog', $organization)
                <a href="{{ route('playground.permissions.index', [$organization, 'resource_id' => $resource->id]) }}" class="rounded-md bg-teal-800 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-900">Permission matrix</a>
                <a href="{{ route('playground.policies.index', [$organization, $resource]) }}" class="rounded-md border border-teal-800 px-4 py-2 text-sm font-semibold text-teal-900 hover:bg-teal-50">Manage policies</a>
            @endcan
        </div>
        <section class="mt-8" aria-labelledby="resource-access">
            <h2 id="resource-access" class="mb-3 text-xl font-semibold">Your access</h2>
            <ul class="grid gap-3 sm:grid-cols-2">
                @foreach ($access as $permission => $granted)
                    <li class="rounded-xl border px-5 py-4 font-semibold {{ $granted ? 'border-teal-300 bg-teal-50 text-teal-950' : 'border-rose-300 bg-rose-50 text-rose-950' }}">
                        {{ ucfirst($permission) }} {{ $granted ? 'allowed' : 'denied' }}
                    </li>
                @endforeach
            </ul>
            @can('requestAccess', $organization)
                <a href="{{ route('playground.access.index', $organization) }}" class="mt-4 inline-block text-sm font-semibold text-teal-900 underline underline-offset-4">My access requests and expiry dates</a>
                @if (in_array(false, $access, true))
                    <details class="mt-4 rounded-xl border border-stone-200 bg-white p-5" @if ($errors->any()) open @endif>
                        <summary class="cursor-pointer font-semibold text-teal-900">Request temporary access</summary>
                        <p class="mt-2 text-sm text-slate-600">An owner reviews your request. Access starts on approval and lasts up to seven days. Explicit deny policies still apply.</p>
                        @if ($errors->any())
                            <p role="alert" class="mt-3 text-rose-900">{{ $errors->first() }}</p>
                        @endif
                        <form method="POST" action="{{ route('playground.access.store', [$organization, $resource]) }}" class="mt-5 grid gap-4 text-sm sm:grid-cols-2">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
                            <label class="grid gap-2 font-medium">Permission
                                <select name="action" class="rounded-md border border-slate-300 bg-white px-3 py-2">
                                    @foreach ($access as $permission => $granted)
                                        @unless ($granted)
                                            <option value="{{ $permission }}" @selected(old('action') === $permission)>{{ ucfirst($permission) }}</option>
                                        @endunless
                                    @endforeach
                                </select>
                            </label>
                            <label class="grid gap-2 font-medium">Duration in hours (1–168)
                                <input type="number" min="1" max="168" required name="hours" value="{{ is_numeric(old('hours')) ? old('hours') : 24 }}" class="rounded-md border border-slate-300 px-3 py-2">
                            </label>
                            <label class="grid gap-2 font-medium sm:col-span-2">Why do you need access?
                                <textarea name="justification" required maxlength="1000" rows="3" placeholder="Describe the task without sharing credentials or sensitive data." class="rounded-md border border-slate-300 px-3 py-2">{{ is_string(old('justification')) ? old('justification') : '' }}</textarea>
                            </label>
                            <button class="justify-self-start rounded-md bg-teal-800 px-4 py-2.5 font-semibold text-white hover:bg-teal-900">Submit request</button>
                        </form>
                    </details>
                @endif
            @endcan
        </section>
        <section class="mt-8 grid gap-5 md:grid-cols-2">
            <form method="POST" action="{{ route('playground.evaluate', [$organization, $resource]) }}" class="rounded-2xl border border-stone-200 bg-white p-6 shadow-sm">
                @csrf
                <label for="action" class="block text-sm font-semibold">Check another action</label>
                <input id="action" name="action" value="{{ old('action', $action ?? 'read') }}" required maxlength="100" spellcheck="false" class="mt-2 w-full rounded-md border border-slate-300 px-3 py-2 font-mono text-sm focus-visible:outline-2 focus-visible:outline-teal-700">
                @error('action') <p role="alert" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
                <button class="mt-5 rounded-md bg-teal-800 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-900">Evaluate access</button>
            </form>
            @isset($allowed)
                <section aria-labelledby="decision-heading" class="rounded-2xl border p-6 {{ $allowed ? 'border-teal-300 bg-teal-50' : 'border-rose-300 bg-rose-50' }}">
                    <h2 id="decision-heading" class="text-2xl font-semibold">{{ $allowed ? 'Allowed' : 'Denied' }}</h2>
                    <p class="mt-2 text-sm text-slate-700">Decision for <code>{{ $action }}</code> on {{ $resource->name }}.</p>
                </section>
            @endisset
        </section>
    @else
        <h1 class="text-4xl font-semibold tracking-tight">{{ $organization->name ?? 'Organizations' }}</h1>
        <p class="mt-3 text-slate-600">{{ isset($organization) ? 'Choose a resource to evaluate your access.' : 'Choose an organization to see its resources.' }}</p>
        @if (session('membership-status'))
            <p role="status" class="mt-5 rounded-lg border border-teal-300 bg-teal-50 px-4 py-3 text-teal-900">{{ session('membership-status') }}</p>
        @endif
        @isset($organization)
            <div class="mt-5 flex flex-wrap gap-3">
                @can('viewSecurity', $organization)
                    <a href="{{ route('playground.security', $organization) }}" class="rounded-md bg-slate-950 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800">Security and risk</a>
                @endcan
                @can('viewAccessRequests', $organization)
                    <a href="{{ route('playground.access.index', $organization) }}" class="rounded-md border border-teal-800 px-4 py-2 text-sm font-semibold text-teal-900 hover:bg-teal-50">Access requests</a>
                @endcan
                @can('manageMemberships', $organization)
                    <a href="{{ route('playground.roles.index', $organization) }}" class="rounded-md bg-teal-800 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-900">Custom roles</a>
                    <a href="{{ route('playground.memberships.index', $organization) }}" class="rounded-md bg-teal-800 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-900">Manage members</a>
                @endcan
                @can('viewCertifications', $organization)
                    <a href="{{ route('playground.reviews.index', $organization) }}" class="rounded-md bg-teal-800 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-900">Access reviews</a>
                @endcan
                @can('manageCatalog', $organization)
                    <a href="{{ route('playground.teams.index', $organization) }}" class="rounded-md bg-teal-800 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-900">Teams</a>
                    <a href="{{ route('playground.permissions.index', $organization) }}" class="rounded-md border border-teal-800 px-4 py-2 text-sm font-semibold text-teal-900 hover:bg-teal-50">Permission matrix</a>
                    <a href="{{ route('playground.resources.index', $organization) }}" class="rounded-md bg-teal-800 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-900">Manage resources</a>
                @endcan
                @can('viewDuties', $organization)
                    <a href="{{ route('playground.duties.index', $organization) }}" class="rounded-md border border-teal-800 px-4 py-2 text-sm font-semibold text-teal-900 hover:bg-teal-50">Separation of duties</a>
                @endcan
                @can('exportAudit', $organization)
                    <a href="{{ route('playground.audit.index', $organization) }}" class="rounded-md border border-teal-800 px-4 py-2 text-sm font-semibold text-teal-900 hover:bg-teal-50">Audit dashboard</a>
                @endcan
            </div>
        @endisset
        <ul class="mt-8 divide-y divide-stone-200 rounded-2xl border border-stone-200 bg-white shadow-sm">
            @forelse (($resources ?? $organizations) as $item)
                <li>
                    <a href="{{ isset($organization) ? route('playground.resource', [$organization, $item]) : route('playground.organization', $item) }}" class="flex items-center justify-between gap-4 rounded-xl px-6 py-4 font-medium hover:bg-teal-50 focus-visible:outline-2 focus-visible:outline-teal-700">
                        <span>{{ $item->name }}</span><span aria-hidden="true" class="text-teal-800">→</span>
                    </a>
                </li>
            @empty
                <li class="px-6 py-5 text-sm text-slate-600">{{ isset($organization) ? 'This organization has no resources yet.' : 'Your account has no organization memberships yet.' }}</li>
            @endforelse
        </ul>
        <div class="mt-5">{{ ($resources ?? $organizations)->links() }}</div>
    @endif
@endsection
