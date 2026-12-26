@extends('playground-layout')

@section('title', 'Viewer dashboard')

@section('content')
    <nav aria-label="Breadcrumb" class="mb-6 text-sm text-slate-600">
        <a href="{{ route('playground.index') }}" class="underline underline-offset-4">Organizations</a>
    </nav>
    <div class="flex flex-wrap items-baseline gap-x-4 gap-y-2">
        <h1 class="text-4xl font-semibold tracking-tight">Viewer dashboard</h1>
        <span class="rounded-md bg-teal-100 px-2.5 py-1 text-xs font-semibold text-teal-950">Read only</span>
    </div>
    <p class="mt-3 text-slate-600">{{ $organization->name }}</p>

    <section class="mt-8" aria-labelledby="viewer-resources">
        <h2 id="viewer-resources" class="mb-4 text-xl font-semibold">Resources</h2>
        <ul class="grid gap-4 sm:grid-cols-2">
            @forelse ($resources as $resource)
                @php
                    $access = $decisions[$resource->id] ?? ['read' => false, 'write' => false];
                @endphp
                <li class="flex flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
                    <h3 class="font-semibold">{{ $resource->name }}</h3>
                    @include('playground-viewer-access')
                    @if ($access['read'])
                        <a href="{{ route('playground.resource', [$organization, $resource]) }}" class="mt-auto w-fit rounded-md border border-teal-800 px-3 py-2 text-sm font-semibold text-teal-900 hover:bg-teal-50" aria-label="Open {{ $resource->name }}">Open resource</a>
                    @endif
                </li>
            @empty
                <li class="rounded-xl border border-stone-200 bg-white p-5 text-sm text-slate-600">This organization has no resources yet.</li>
            @endforelse
        </ul>
        <div class="mt-5">{{ $resources->links() }}</div>
    </section>
@endsection
