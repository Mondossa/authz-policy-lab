@extends('playground-layout')

@section('title', 'Sign in to Policy playground')

@section('content')
    <section class="mx-auto max-w-md rounded-2xl border border-stone-200 bg-white p-6 shadow-sm sm:p-9">
        <h1 class="text-3xl font-semibold tracking-tight">Sign in</h1>
        <p class="mt-2 text-sm text-slate-600">Use your account to evaluate your access to organization resources.</p>
        <form method="POST" action="{{ route('login.store') }}" class="mt-7 space-y-5">
            @csrf
            <div>
                <label for="email" class="block text-sm font-medium">Email</label>
                <input id="email" name="email" type="email" value="{{ old('email') }}" required autocomplete="username" class="mt-2 w-full rounded-md border border-slate-300 px-3 py-2 focus-visible:outline-2 focus-visible:outline-teal-700">
                @error('email') <p role="alert" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="password" class="block text-sm font-medium">Password</label>
                <input id="password" name="password" type="password" required autocomplete="current-password" class="mt-2 w-full rounded-md border border-slate-300 px-3 py-2 focus-visible:outline-2 focus-visible:outline-teal-700">
                @error('password') <p role="alert" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
            </div>
            <button class="w-full rounded-md bg-teal-800 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-900">Sign in</button>
        </form>
    </section>
@endsection
