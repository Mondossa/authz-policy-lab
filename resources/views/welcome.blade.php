<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Test how roles and resource attributes determine access in a tenant-scoped policy playground.">
    <title>Policy Lab — Authorization playground</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-[#eeeee5] text-[#172b26] antialiased">
    <header class="border-b border-[#243c32]/15">
        <nav aria-label="Main navigation" class="mx-auto flex max-w-7xl items-center justify-between gap-5 px-6 py-5 sm:px-10">
            <a href="{{ url('/') }}" class="inline-flex items-center gap-3 text-lg font-semibold tracking-tight">
                <span aria-hidden="true" class="grid size-8 place-items-center rounded-lg bg-[#213f36] text-base text-[#e2edac]">P</span>
                Policy Lab
            </a>
            <a href="{{ route('playground.index') }}" class="rounded-md border border-[#243c32]/30 px-3 py-2 text-sm font-semibold hover:bg-white focus-visible:outline-2 focus-visible:outline-offset-2">
                @auth('web') Open playground @else Sign in @endauth
            </a>
        </nav>
    </header>
    <main>
        <section aria-labelledby="hero" class="mx-auto grid max-w-7xl items-center gap-12 px-6 py-14 sm:px-10 sm:py-20 lg:grid-cols-[1.03fr_1fr] lg:gap-16 lg:py-24">
            <div>
                <h1 id="hero" class="max-w-2xl text-5xl leading-[0.96] font-semibold tracking-[-0.065em] sm:text-7xl">
                    Who can do <span class="text-[#36634f]">what?</span>
                </h1>
                <p class="mt-6 max-w-md text-lg leading-relaxed text-[#465950]">
                    Pick an organization and resource, then test an action with your account. See how membership, ownership, and policy rules determine access.
                </p>
                <a href="{{ route('playground.index') }}" class="mt-8 inline-flex items-center gap-5 rounded-lg bg-[#213f36] px-5 py-3 font-semibold text-white hover:bg-[#31594b] focus-visible:outline-2 focus-visible:outline-offset-4">
                    Open playground <span aria-hidden="true">↗</span>
                </a>
            </div>
            <figure class="overflow-hidden rounded-2xl border border-[#29473d] bg-[#142c25] text-[#f1f5e8] shadow-xl shadow-[#193a2a]/15">
                <figcaption class="flex items-center justify-between gap-3 border-b border-white/15 px-6 py-4 text-sm sm:px-8">
                    <span class="font-semibold">Example decision</span>
                    <span class="font-mono text-xs text-[#c2d2c5]">Playground demo</span>
                </figcaption>
                <div class="space-y-5 px-6 py-6 sm:px-8 sm:py-8">
                    <dl class="space-y-4 text-sm">
                        <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-white/10 pb-3"><dt class="text-[#c2d2c5]">Resource</dt><dd class="font-semibold">Project brief</dd></div>
                        <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-white/10 pb-3"><dt class="text-[#c2d2c5]">Role</dt><dd class="font-mono">member</dd></div>
                        <div class="flex flex-wrap items-baseline justify-between gap-2"><dt class="text-[#c2d2c5]">Action</dt><dd class="font-mono">read</dd></div>
                    </dl>
                    <div class="flex items-center justify-between gap-3 rounded-lg bg-[#dce99f] px-4 py-3 text-[#203829]">
                        <span class="text-sm">Matching allow rule</span>
                        <strong class="text-sm"><span aria-hidden="true">✓</span> Allowed</strong>
                    </div>
                </div>
            </figure>
        </section>
        <section aria-label="How evaluation works" class="border-y border-[#243c32]/15 bg-[#f7f7ef]">
            <div class="mx-auto grid max-w-7xl divide-y divide-[#243c32]/15 px-6 sm:px-10 md:grid-cols-3 md:divide-x md:divide-y-0">
                <section class="py-7 md:pr-8">
                    <h2 class="text-base font-semibold">Organization boundaries</h2>
                    <p class="mt-2 text-sm leading-relaxed text-[#465950]">See resources within organizations where you have an active membership.</p>
                </section>
                <section class="py-7 md:px-8">
                    <h2 class="text-base font-semibold">Policy decisions</h2>
                    <p class="mt-2 text-sm leading-relaxed text-[#465950]">Access starts denied. A matching allow rule grants it unless a deny rule also matches.</p>
                </section>
                <section class="py-7 md:pl-8">
                    <h2 class="text-base font-semibold">Read-only evaluation</h2>
                    <p class="mt-2 text-sm leading-relaxed text-[#465950]">Test an action to preview the decision while leaving the resource untouched.</p>
                </section>
            </div>
        </section>
    </main>
</body>
</html>
