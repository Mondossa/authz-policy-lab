@extends('playground-layout')

@section('title', 'Policy impact preview')

@section('content')
    <p class="mb-4 text-sm text-slate-600">This preview compares role policies. Individual temporary grants are excluded. Explicit denials override them.</p>
    <a href="{{ route('playground.policies.index', [$organization, $resource]) }}" class="text-sm font-medium text-teal-900 underline underline-offset-4">Back to policy editor</a>
    <h1 class="mt-5 text-4xl font-semibold tracking-tight">Policy impact preview</h1>
    <p class="mt-2 text-slate-600">{{ $resource->name }} · {{ $organization->name }}</p>

    <section aria-labelledby="pending-change" class="mt-7 rounded-2xl border border-teal-200 bg-teal-50 p-5 sm:p-6">
        <h2 id="pending-change" class="text-lg font-semibold">{{ isset($version) ? 'Restore version #'.$version->id : ($proposal === null ? 'Remove policy' : ($policy === null ? 'Add policy' : 'Update policy')) }}</h2>
        @php($definition = $proposal ?? $policy)
        <p class="mt-2 text-sm">
            {{ ucfirst($definition->effect->value) }} <code>{{ $definition->action }}</code> for {{ str($definition->role->value)->headline() }}
            @if ($policy !== null)
                <span class="text-slate-600">(policy #{{ $policy->getKey() }})</span>
            @endif
        </p>
        @if ($definition->environment || $definition->starts_at || $definition->ends_at || $definition->owner_only)
            <ul class="mt-2 list-inside list-disc text-sm text-slate-700">
                @if ($definition->environment !== null)<li>Environment {{ $definition->environment }}</li>@endif
                @if ($definition->starts_at !== null)<li>Starts {{ $definition->starts_at->utc()->format('Y-m-d H:i:s') }} UTC</li>@endif
                @if ($definition->ends_at !== null)<li>Ends {{ $definition->ends_at->utc()->format('Y-m-d H:i:s') }} UTC</li>@endif
                @if ($definition->owner_only)<li>Requires resource ownership</li>@endif
            </ul>
        @endif
        <p class="mt-3 text-sm text-teal-950">This preview is read-only. Publish to apply the change and record it in the audit trail.</p>
    </section>

    <p class="mt-7 text-sm text-slate-600">
        Evaluated in <code>{{ $comparison['environment'] }}</code> at {{ $comparison['evaluated_at'] }}.
        Each role is simulated without ownership. When the resource has an active owner, their role is also shown with ownership.
    </p>

    @foreach ($comparison['actions'] as $action => $rows)
        <div class="mt-4 overflow-x-auto rounded-xl border border-stone-200 bg-white">
            <table class="w-full min-w-lg text-left text-sm">
                <caption class="px-4 py-3 text-left text-base font-semibold">Access for <code>{{ $action }}</code></caption>
                <thead class="border-y border-stone-200 bg-stone-50 text-slate-700">
                    <tr>
                        <th scope="col" class="w-1/5 px-4 py-2">Role</th>
                        <th scope="col" class="w-2/5 px-4 py-2">Current access</th>
                        <th scope="col" class="w-2/5 px-4 py-2">Proposed access</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-stone-200">
                    @foreach ($rows as $row)
                        @php($changed = $row['current']['allowed'] !== $row['proposed']['allowed'])
                        <tr @class(['bg-teal-50/70' => $changed])>
                            <th scope="row" class="px-4 py-3 align-top">
                                {{ str($row['role']->value)->headline() }}
                                @if ($row['owns_resource'])
                                    <span class="block text-xs font-normal text-slate-600">Resource owner</span>
                                @endif
                            </th>
                            @foreach (['current', 'proposed'] as $side)
                                @php($decision = $row[$side])
                                <td class="px-4 py-3 align-top">
                                    <span @class(['font-semibold', 'text-teal-800' => $decision['allowed'], 'text-rose-800' => ! $decision['allowed']])>{{ $decision['allowed'] ? 'Allowed' : 'Denied' }}</span>
                                    @if ($side === 'proposed' && $changed)
                                        <span class="ml-1 rounded-full bg-teal-100 px-2 py-0.5 text-xs font-medium text-teal-950">{{ $decision['allowed'] ? 'Access granted' : 'Access removed' }}</span>
                                    @endif
                                    <p class="mt-1 text-slate-700">{{ $decision['reason'] }}</p>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach

    <form method="POST" action="{{ $publishUrl }}" class="mt-7 flex flex-wrap items-center gap-4">
        @csrf
        @if ($proposal === null)
            @method('DELETE')
        @elseif ($policy !== null && ! isset($version))
            @method('PUT')
        @endif
        <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
        @foreach ($fields as $name => $value)
            @if ($value !== null)
                <input type="hidden" name="{{ $name }}" value="{{ is_bool($value) ? (int) $value : $value }}">
            @endif
        @endforeach
        <button type="submit" class="rounded-md bg-teal-800 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-900">{{ isset($version) ? 'Restore as new version' : ($proposal === null ? 'Publish removal' : 'Publish policy') }}</button>
        <a href="{{ route('playground.policies.index', [$organization, $resource]) }}" class="text-sm font-medium text-slate-700 underline underline-offset-4">Cancel</a>
    </form>
@endsection
