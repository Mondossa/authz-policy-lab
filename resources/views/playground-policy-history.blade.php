@extends('playground-layout')

@section('title', 'Policy version history')

@section('content')
    <a class="text-sm font-medium text-teal-900 underline underline-offset-4" href="{{ route('playground.policies.index', [$organization, $resource]) }}">Back to policy editor</a>
    <h1 class="mt-5 text-4xl font-semibold tracking-tight">Policy version history</h1>
    <p class="mt-2 text-slate-600">{{ $resource->name }} · {{ $organization->name }}</p>
    @if (session('policy-status'))
        <p role="status" class="mt-5 rounded-lg bg-teal-50 p-4 text-teal-950">{{ session('policy-status') }}</p>
    @endif
    <ol class="mt-7 divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
        @forelse ($versions as $version)
            @php($rule = $version->definition)
            <li class="flex flex-wrap items-center justify-between gap-4 p-5">
                <div class="min-w-0 space-y-1 break-words">
                    <p class="text-xs text-slate-600">Policy #{{ $version->policy_id }} · Version #{{ $version->id }} · {{ $version->created_at->utc()->format('Y-m-d H:i:s') }} UTC</p>
                    <h2 class="font-semibold">{{ ucfirst($version->change) }} @if ($version->restored_from) from #{{ $version->restored_from }} @endif</h2>
                    <p>{{ ucfirst($rule['effect']) }} <code>{{ $rule['action'] }}</code> for {{ str($rule['role'])->headline() }}</p>
                    <div class="text-sm text-slate-600">
                        @if ($rule['owner_only'])<p>Resource owner only</p>@endif
                        @if ($rule['environment'] !== null)<p>Environment {{ $rule['environment'] }}</p>@endif
                        @if ($rule['starts_at'])<p>Starts {{ $rule['starts_at'] }}</p>@endif
                        @if ($rule['ends_at'])<p>Ends {{ $rule['ends_at'] }}</p>@endif
                    </div>
                </div>
                @if ($version->change !== 'deleted')
                    <a class="rounded-md border border-teal-700 px-4 py-2 text-sm font-semibold text-teal-900 hover:bg-teal-50" href="{{ route('playground.policies.history.preview', [$organization, $resource, $version]) }}">Preview restore</a>
                @endif
            </li>
        @empty
            <li class="p-5 text-slate-600">No policy versions have been recorded yet.</li>
        @endforelse
    </ol>
    <div class="mt-5">{{ $versions->links() }}</div>
@endsection
