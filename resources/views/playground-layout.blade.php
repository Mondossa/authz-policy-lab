<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Policy playground')</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-stone-100 text-slate-900 antialiased">
    <header class="border-b border-slate-800 bg-slate-950 text-white">
        <div class="mx-auto flex max-w-5xl items-center justify-between gap-4 px-6 py-5">
            <a href="{{ route('playground.index') }}" class="font-semibold tracking-tight">Policy playground</a>
            @auth('web')
                <a href="{{ route('two-factor.settings') }}" class="ml-auto mr-4 text-sm font-semibold hover:underline">Security</a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="rounded-md border border-slate-600 px-3 py-2 text-sm hover:bg-slate-800">Sign out</button>
                </form>
            @endauth
        </div>
    </header>
    <main class="mx-auto max-w-5xl px-6 py-10 sm:py-16">
        @yield('content')
    </main>
</body>
</html>
