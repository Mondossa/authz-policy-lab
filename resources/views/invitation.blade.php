@extends('playground-layout')

@section('title', 'Organization invitation')

@section('content')
    <section class="mx-auto max-w-lg rounded-2xl border border-stone-200 bg-white p-8 shadow-sm">
        <p class="text-sm font-semibold uppercase tracking-widest text-teal-800">Organization invitation</p>
        <h1 class="mt-3 break-words text-3xl font-semibold tracking-tight">Join {{ $invitation->organization->name }}</h1>
        <p class="mt-3 break-all text-slate-600">{{ $invitation->email }}</p>
        <p class="mt-1 text-sm text-slate-600">{{ str($invitation->role->value)->headline() }} &middot; Expires {{ $invitation->expires_at->diffForHumans() }}</p>
        @if ($errors->any())
            <p role="alert" class="mt-4 text-rose-900">{{ $errors->first() }}</p>
        @endif
        <form method="POST" action="{{ $invitation->acceptanceUrl() }}" class="mt-6 grid gap-5">
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
            @guest('web')
                <label class="grid gap-2 text-sm font-medium">Full name
                    <input required name="name" autocomplete="name" maxlength="255" value="{{ is_string(old('name')) ? old('name') : '' }}" class="rounded-md border border-slate-300 px-3 py-2">
                </label>
                <label class="grid gap-2 text-sm font-medium">Password (12–72 characters)
                    <input required type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" class="rounded-md border border-slate-300 px-3 py-2">
                </label>
                <label class="grid gap-2 text-sm font-medium">Confirm password
                    <input required type="password" name="password_confirmation" autocomplete="new-password" class="rounded-md border border-slate-300 px-3 py-2">
                </label>
            @endguest
            <button class="rounded-md bg-teal-800 px-4 py-3 font-semibold text-white hover:bg-teal-900">
                {{ auth('web')->check() ? 'Accept invitation' : 'Create account and join' }}
            </button>
        </form>
    </section>
@endsection
