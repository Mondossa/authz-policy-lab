@extends('playground-layout')

@section('title', 'View resource')

@section('content')
    <nav aria-label="Breadcrumb" class="mb-6 text-sm text-slate-600">
        <a href="{{ route('playground.organization', $organization) }}" class="underline underline-offset-4">Back to viewer dashboard</a>
    </nav>
    <div class="flex flex-wrap items-baseline gap-x-4 gap-y-2">
        <h1 class="text-4xl font-semibold tracking-tight">{{ $resource->name }}</h1>
        <span class="rounded-md bg-teal-100 px-2.5 py-1 text-xs font-semibold text-teal-950">Read only</span>
    </div>
    <section class="mt-7 rounded-xl border border-stone-200 bg-white p-6 shadow-sm" aria-labelledby="viewer-access">
        <h2 id="viewer-access" class="mb-3 text-xl font-semibold">Your access</h2>
        @include('playground-viewer-access')

        @if ($access['read'])
            <dl class="mt-5 grid gap-4 border-t border-stone-200 pt-5 sm:grid-cols-2">
                <div><dt class="text-sm text-slate-600">Organization</dt><dd class="mt-1 font-medium">{{ $organization->name }}</dd></div>
                <div><dt class="text-sm text-slate-600">Resource ID</dt><dd class="mt-1 font-mono text-sm">{{ $resource->id }}</dd></div>
            </dl>
        @else
            <p class="mt-4 text-sm text-slate-700">Your current policy does not allow you to open this resource.</p>
        @endif

        @isset($allowed)
            <p class="mt-4 text-sm text-slate-700">Action <code>{{ $action }}</code> · {{ $allowed ? 'Allowed' : 'Denied' }}</p>
        @endisset
    </section>
@endsection
