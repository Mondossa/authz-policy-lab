@extends('playground-layout')

@section('title', 'Two-factor authentication')

@section('content')
    <section class="mx-auto max-w-xl rounded-2xl border border-stone-200 bg-white p-6 shadow-sm sm:p-9">
        <p class="text-xs font-bold uppercase tracking-widest text-teal-800">Account security</p>
        @if ($errors->any())
            <p role="alert" class="mt-4 rounded-lg bg-rose-50 p-3 text-sm text-rose-900">{{ $errors->first() }}</p>
        @endif
        @if (session('status'))
            <p role="status" class="mt-4 rounded-lg bg-teal-50 p-3 text-sm text-teal-950">{{ session('status') }}</p>
        @endif
        @if ($challenge ?? false)
            <h1 class="mt-3 text-3xl font-semibold tracking-tight">Verify your sign-in</h1>
            <p class="mt-3 text-slate-600">Enter the six-digit code from your authenticator app or one unused recovery code. This sign-in expires after five minutes.</p>
            <form method="POST" action="{{ route('two-factor.verify') }}" class="mt-6 grid gap-4">
                @csrf
                <label class="grid gap-2 text-sm font-semibold">Authenticator or recovery code
                    <input name="code" required autofocus autocomplete="one-time-code" spellcheck="false" maxlength="64" class="rounded-md border border-slate-300 p-3 font-mono">
                </label>
                <button class="rounded-md bg-teal-800 px-4 py-3 font-semibold text-white hover:bg-teal-900">Verify and sign in</button>
                <a href="{{ route('login') }}" class="text-center text-sm text-teal-900 underline">Return to sign in</a>
            </form>
        @elseif (isset($codes))
            <h1 class="mt-3 text-3xl font-semibold tracking-tight">Save your recovery codes</h1>
            <p class="mt-3 text-slate-600">Two-factor authentication is on. Save these codes in a password manager now. Each works once. They will not be shown again and all previous recovery codes are invalid.</p>
            <ul class="mt-5 grid gap-2 rounded-xl bg-stone-100 p-4 text-center font-mono text-sm text-slate-900">
                @foreach ($codes as $code)
                    <li class="break-all select-all">{{ $code }}</li>
                @endforeach
            </ul>
            <a href="{{ route('two-factor.continue') }}" class="mt-6 block rounded-md bg-teal-800 px-4 py-3 text-center font-semibold text-white hover:bg-teal-900">I saved my codes</a>
        @else
            <h1 class="mt-3 text-3xl font-semibold tracking-tight">Two-factor authentication</h1>
            <p class="mt-3 text-slate-600">{{ $required ? 'Required because you are an owner or admin. This protects your account across all organizations.' : 'Optional for your account. Add an authenticator app to protect your sign-ins.' }}</p>
            @if ($recovered)
                <p class="mt-4 rounded-lg bg-amber-50 p-3 text-amber-950">Recovery code used. Lost your device? For five minutes you can pair a replacement with your password.</p>
            @endif
            @if ($pairing)
                <h2 class="mt-6 text-lg font-semibold">1. Pair your authenticator</h2>
                <p class="mt-2 text-sm text-slate-600">Scan this QR code in an authenticator app within ten minutes. Keep the setup key private.</p>
                <img class="mx-auto my-3 max-w-full" width="240" height="240" alt="Authenticator setup QR code" src="data:image/svg+xml;base64,{{ $pairing['qr'] }}">
                <details class="text-sm">
                    <summary class="cursor-pointer font-medium text-teal-900">Enter a setup key instead</summary>
                    <code class="mt-2 block break-all rounded bg-stone-100 p-3 select-all">{{ $pairing['secret'] }}</code>
                </details>
                <form method="POST" action="{{ route('two-factor.confirm') }}" class="mt-6 grid gap-4">
                    @csrf
                    <label class="grid gap-2 font-semibold">2. Enter the six-digit code
                        <input name="code" required autocomplete="one-time-code" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" class="rounded-md border border-slate-300 p-3 font-mono tracking-widest">
                    </label>
                    <button class="rounded-md bg-teal-800 px-4 py-3 font-semibold text-white hover:bg-teal-900">Confirm authenticator</button>
                </form>
            @else
                @if ($enabled)
                    <p class="mt-5 rounded-xl bg-teal-50 p-4 font-semibold text-teal-950">Enabled &middot; {{ $remaining }} recovery {{ Str::plural('code', $remaining) }} left</p>
                @endif
                <p class="mt-5 text-sm text-slate-600">Enabling, replacing or disabling your authenticator revokes your personal API tokens. Other browser sessions will need to sign in again.</p>
                @foreach ($enabled ? ['begin', 'regenerate', ...($required ? [] : ['disable'])] : ['begin'] as $operation)
                    @php
                        $label = match ($operation) {
                            'begin' => $enabled ? 'Replace authenticator' : 'Set up authenticator',
                            'regenerate' => 'Replace recovery codes',
                            'disable' => 'Disable two-factor authentication',
                        };
                    @endphp
                    <details class="mt-5 border-t border-stone-200 pt-5" @if (!$enabled || ($operation === 'begin' && $recovered)) open @endif>
                        <summary class="cursor-pointer font-semibold {{ $operation === 'disable' ? 'text-rose-900' : 'text-teal-900' }}">{{ $label }}</summary>
                        <form method="POST" action="{{ route('two-factor.'.$operation) }}" class="mt-4 grid gap-4 text-sm">
                            @csrf
                            @if ($operation === 'disable')
                                @method('DELETE')
                            @endif
                            <label class="grid gap-2 font-medium">Current password
                                <input type="password" required name="current_password" autocomplete="current-password" class="rounded-md border border-slate-300 p-3">
                            </label>
                            @if ($enabled && ! ($operation === 'begin' && $recovered))
                                <label class="grid gap-2 font-medium">Fresh authenticator or unused recovery code
                                    <input name="code" required autocomplete="one-time-code" maxlength="64" spellcheck="false" class="rounded-md border border-slate-300 p-3 font-mono">
                                </label>
                            @endif
                            <button class="rounded-md px-4 py-3 font-semibold text-white {{ $operation === 'disable' ? 'bg-rose-800 hover:bg-rose-900' : 'bg-teal-800 hover:bg-teal-900' }}">{{ $label }}</button>
                        </form>
                    </details>
                @endforeach
            @endif
        @endif
    </section>
@endsection
