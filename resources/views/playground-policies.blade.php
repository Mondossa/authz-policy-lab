@extends('playground-layout')

@section('title', 'Manage policies')

@section('content')
    <nav aria-label="Breadcrumb" class="mb-6 flex flex-wrap gap-2 text-sm text-slate-600">
        <a href="{{ route('playground.index') }}" class="underline underline-offset-4">Organizations</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('playground.organization', $organization) }}" class="underline underline-offset-4">{{ $organization->name }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('playground.resource', [$organization, $resource]) }}" class="underline underline-offset-4">{{ $resource->name }}</a>
    </nav>
    <h1 class="text-4xl font-semibold tracking-tight">Manage policies</h1>
    @can('restorePolicy', $organization)
        <a class="mt-3 inline-block font-medium text-teal-900 underline underline-offset-4" href="{{ route('playground.policies.history', [$organization, $resource]) }}">Version history</a>
    @endcan
    <p class="mt-2 text-slate-600">{{ $resource->name }} · {{ $organization->name }}</p>

    @if (session('policy-status'))
        <p role="status" class="mt-6 rounded-lg border border-teal-300 bg-teal-50 px-4 py-3 text-teal-900">{{ session('policy-status') }}</p>
    @endif
    @if ($errors->any())
        <ul role="alert" class="mt-6 list-disc rounded-lg border border-rose-300 bg-rose-50 py-3 pl-8 pr-4 text-sm text-rose-900">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <section aria-labelledby="add-policy" class="mt-8 rounded-2xl border border-stone-200 bg-white p-6 shadow-sm">
        <h2 id="add-policy" class="text-xl font-semibold">Add a policy</h2>
        <form method="POST" action="{{ route('playground.policies.store', [$organization, $resource]) }}" class="mt-5 space-y-4">
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
            @include('playground-policy-fields', ['policy' => null])
            <div class="flex flex-wrap gap-3">
                <button type="submit" formaction="{{ route('playground.policies.preview.store', [$organization, $resource]) }}" class="rounded-md border border-teal-700 px-4 py-2.5 text-sm font-semibold text-teal-900 hover:bg-teal-50">Preview changes</button>
                <button type="submit" class="rounded-md bg-teal-800 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-900">Add policy</button>
            </div>
        </form>
    </section>

    <section aria-labelledby="current-policies" class="mt-9">
        <h2 id="current-policies" class="mb-4 text-xl font-semibold">Current policies</h2>
        <ul class="space-y-3">
            @forelse ($policies as $policy)
                <li>
                    <details class="rounded-xl border border-stone-200 bg-white p-4 sm:p-5">
                        <summary class="cursor-pointer font-medium">
                            {{ ucfirst($policy->effect->value) }} <code>{{ $policy->action }}</code> for {{ str($policy->role->value)->headline() }}
                        </summary>
                        <form method="POST" action="{{ route('playground.policies.update', [$organization, $resource, $policy]) }}" class="mt-5 space-y-4">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                            @include('playground-policy-fields')
                            <div class="flex flex-wrap gap-3">
                                <button type="submit" formaction="{{ route('playground.policies.preview.update', [$organization, $resource, $policy]) }}" class="rounded-md border border-teal-700 px-4 py-2 text-sm font-semibold text-teal-900 hover:bg-teal-50">Preview changes</button>
                                <button type="submit" class="rounded-md bg-teal-800 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-900">Save changes</button>
                            </div>
                        </form>
                        <form method="POST" action="{{ route('playground.policies.destroy', [$organization, $resource, $policy]) }}" class="mt-4 flex flex-wrap gap-3 border-t border-stone-200 pt-4">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                            <button type="submit" formaction="{{ route('playground.policies.preview.destroy', [$organization, $resource, $policy]) }}" class="rounded-md border border-stone-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-stone-50">Preview removal</button>
                            <button type="submit" class="rounded-md border border-rose-300 px-3 py-2 text-sm font-semibold text-rose-800 hover:bg-rose-50">Delete policy</button>
                        </form>
                    </details>
                </li>
            @empty
                <li class="rounded-xl border border-stone-200 bg-white p-5 text-sm text-slate-600">There are no policies for this resource yet.</li>
            @endforelse
        </ul>
        <div class="mt-5">{{ $policies->links() }}</div>
    </section>
@endsection
