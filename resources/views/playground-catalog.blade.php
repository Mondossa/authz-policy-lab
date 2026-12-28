@extends('playground-layout')

@section('title', isset($resource) ? 'Edit resource' : 'Manage resources')

@section('content')
    <nav aria-label="Breadcrumb" class="mb-6 flex flex-wrap gap-2 text-sm text-slate-600">
        <a href="{{ route('playground.index') }}" class="underline underline-offset-4">Organizations</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('playground.organization', $organization) }}" class="underline underline-offset-4">{{ $organization->name }}</a>
        @isset($resource)
            <span aria-hidden="true">/</span>
            <a href="{{ route('playground.resources.index', $organization) }}" class="underline underline-offset-4">Manage resources</a>
        @endisset
    </nav>

    <div class="flex flex-wrap items-start justify-between gap-4">
        <h1 class="text-4xl font-semibold tracking-tight">{{ isset($resource) ? 'Edit '.$resource->name : 'Manage resources' }}</h1>
        @isset($resource)
            <a href="{{ route('playground.policies.index', [$organization, $resource]) }}" class="rounded-md border border-teal-800 px-4 py-2 text-sm font-semibold text-teal-900 hover:bg-teal-50">Manage policies</a>
        @endisset
    </div>

    @if (session('catalog-status'))
        <p role="status" class="mt-5 rounded-lg border border-teal-300 bg-teal-50 px-4 py-3 text-teal-900">{{ session('catalog-status') }}</p>
    @endif
    @if ($errors->any())
        <ul role="alert" class="mt-5 list-disc rounded-lg border border-rose-300 bg-rose-50 py-3 pl-8 pr-4 text-sm text-rose-900">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <div class="mt-8 grid items-start gap-8 lg:grid-cols-2">
        <section aria-labelledby="resource-form-heading" class="rounded-2xl border border-stone-200 bg-white p-6 shadow-sm">
            <h2 id="resource-form-heading" class="text-xl font-semibold">{{ isset($resource) ? 'Resource details' : 'Create resource' }}</h2>
            @php
                $name = old('name', $resource->name ?? '');
                $selectedOwner = old('owner_id', $resource->owner_id ?? null);
            @endphp
            <form method="POST" action="{{ isset($resource) ? route('playground.resources.update', [$organization, $resource]) : route('playground.resources.store', $organization) }}" class="mt-5 space-y-5">
                @csrf
                @isset($resource)
                    @method('PUT')
                @endisset
                <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <label class="grid gap-2 text-sm font-medium">
                    Name
                    <input name="name" value="{{ is_string($name) ? $name : '' }}" required maxlength="255" class="w-full rounded-md border border-slate-300 px-3 py-2">
                </label>
                <label class="grid gap-2 text-sm font-medium">
                    Resource owner (optional)
                    <select name="owner_id" class="w-full rounded-md border border-slate-300 bg-white px-3 py-2">
                        <option value="">No owner</option>
                        @foreach ($owners as $ownerId => $ownerName)
                            <option value="{{ $ownerId }}" @selected(is_scalar($selectedOwner) && (string) $selectedOwner === (string) $ownerId)>{{ $ownerName }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="rounded-md bg-teal-800 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-900">
                    {{ isset($resource) ? 'Save changes' : 'Create resource' }}
                </button>
            </form>
        </section>

        @isset($resource)
            <section aria-labelledby="delete-resource" class="rounded-2xl border border-rose-200 bg-white p-6">
                <h2 id="delete-resource" class="text-xl font-semibold text-rose-950">Delete resource</h2>
                <p class="mt-2 text-sm text-slate-700">Deleting this resource also removes its policies.</p>
                <form method="POST" action="{{ route('playground.resources.destroy', [$organization, $resource]) }}" class="mt-5 space-y-4">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <label class="flex items-start gap-2 text-sm">
                        <input type="checkbox" name="confirm_delete" value="1" required class="mt-1 accent-rose-800">
                        Delete this resource and its policies.
                    </label>
                    <button class="rounded-md border border-rose-300 px-4 py-2 text-sm font-semibold text-rose-900 hover:bg-rose-50">Delete resource</button>
                </form>
            </section>
        @else
            <section aria-labelledby="catalog-resources">
                <h2 id="catalog-resources" class="mb-4 text-xl font-semibold">Organization resources</h2>
                <ul class="divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
                    @forelse ($resources as $item)
                        <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
                            <a href="{{ route('playground.resource', [$organization, $item]) }}" class="font-medium text-slate-900 underline-offset-4 hover:underline">{{ $item->name }}</a>
                            <div class="flex flex-wrap gap-4 text-sm font-semibold text-teal-900">
                                <a href="{{ route('playground.resources.edit', [$organization, $item]) }}" aria-label="Edit {{ $item->name }}" class="underline underline-offset-4">Edit</a>
                                <a href="{{ route('playground.permissions.index', [$organization, 'resource_id' => $item->id]) }}" aria-label="View permissions for {{ $item->name }}" class="underline underline-offset-4">View permissions</a>
                                <a href="{{ route('playground.policies.index', [$organization, $item]) }}" aria-label="Manage policies for {{ $item->name }}" class="underline underline-offset-4">Manage policies</a>
                            </div>
                        </li>
                    @empty
                        <li class="px-5 py-4 text-sm text-slate-600">This organization has no resources yet.</li>
                    @endforelse
                </ul>
                <div class="mt-5">{{ $resources->links() }}</div>
            </section>
        @endisset
    </div>
@endsection
