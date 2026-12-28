<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Policy playground')</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-stone-100 text-slate-900 antialiased">
    <header class="border-b border-slate-800 bg-slate-950 text-white">
        <div class="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-3 px-6 py-5">
            <a href="{{ route('playground.index') }}" class="font-semibold tracking-tight">Policy playground</a>
            @auth('web')
                @unless (request()->routeIs('two-factor.*'))
                    <a href="{{ route('notifications.index') }}" data-notifications data-summary="{{ route('notifications.summary') }}" data-live="{{ route('notifications.live') }}" class="ml-auto inline-flex items-center gap-2 rounded-md px-2 py-2 text-sm font-semibold hover:bg-slate-800">
                        <svg aria-hidden="true" viewBox="0 0 24 24" class="size-5 fill-none stroke-current" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9a6 6 0 0 1 12 0c0 6 2 6 2 8H4c0-2 2-2 2-8Zm4 11a2.5 2.5 0 0 0 4 0"/></svg>
                        <span class="sr-only sm:not-sr-only">Notifications</span>
                        <span data-unread hidden class="rounded-full bg-teal-300 px-2 py-0.5 text-xs font-bold text-slate-950"></span>
                    </a>
                    <a data-toast hidden role="status" aria-live="polite" href="{{ route('notifications.index') }}" class="fixed right-4 bottom-5 left-4 z-50 rounded-xl border border-teal-700 bg-slate-950 p-4 text-sm text-white shadow-xl sm:left-auto sm:max-w-sm"></a>
                @endunless
                <a href="{{ route('two-factor.settings') }}" class="text-sm font-semibold hover:underline">Security</a>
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
