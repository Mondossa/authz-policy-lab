@extends('playground-layout')
@section('title', 'Review permission')
@section('content')
    <a href="{{ route('playground.reviews.show', [$organization, $campaign]) }}" class="text-sm text-teal-900 underline">Back to campaign</a>
    <h1 class="mt-5 text-3xl font-semibold">Review permission #{{ $item->id }}</h1>
    <p class="mt-3">{{ $item->person }} #{{ $item->user_id }} · {{ str($item->role)->headline() }} · {{ $item->action }} on {{ $item->resource_name }} #{{ $item->resource_id }}</p>
    <section class="my-6 rounded-2xl border border-stone-200 bg-white p-6">
        @if ($changed)
            <h2 class="text-xl font-semibold">Access changed since capture</h2>
            <p class="mt-2">Close this outdated item without certifying or changing access. Start a new campaign to assess current permissions.</p>
        @else
            <h2 class="text-xl font-semibold">Revocation preview</h2>
            <p class="my-3 font-semibold text-rose-900">Allowed → Denied · 1 person · 1 resource · 1 action</p>
            @foreach ($sources['custom_roles'] ?? [] as $role)
                <p>Exclude this person from grant #{{ $role['grant_id'] }} on custom role {{ $role['name'] }}. Their other role permissions stay intact.</p>
            @endforeach
            @foreach ($sources['teams'] ?? [] as $team)
                <p>Exclude this person from grant #{{ $team['grant_id'] }} on {{ $team['name'] }}. They will stay on the team.</p>
            @endforeach
            @foreach ($sources['policies'] as $grant)
                <p>Exclude this membership from policy #{{ $grant['id'] }} for this role and action, including future edits to this rule.</p>
            @endforeach
            @if ($sources['temporary_until'])
                <p>Cancel temporary access ending {{ $sources['temporary_until'] }}.</p>
            @endif
            <p class="mt-4 text-sm text-slate-600">Other people and shared policies stay unchanged. A new policy or grant can restore access. Retaining or flagging leaves current access and expiry dates unchanged.</p>
        @endif
    </section>
    <form method="POST" action="{{ route('playground.reviews.decide', [$organization, $campaign, $item->id]) }}">
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ Str::uuid() }}">
        <input type="hidden" name="preview" value="{{ $preview }}">
        <label class="grid gap-2 text-sm font-semibold">Decision justification
            <textarea required maxlength="1000" rows="4" name="justification" class="rounded-lg border border-slate-300 bg-white p-3 font-normal">{{ old('justification') }}</textarea>
        </label>
        @if ($errors->any())
            <p role="alert" class="mt-3 text-rose-900">{{ $errors->first() }}</p>
        @endif
        <div class="mt-5 flex flex-wrap gap-3 text-sm font-semibold">
            @if ($changed)
                <button name="decision" value="superseded" class="rounded-md bg-slate-900 px-4 py-3 text-white">Close as changed</button>
            @else
                <button name="decision" value="retain" class="rounded-md bg-teal-800 px-4 py-3 text-white">Retain</button>
                @if ($item->status === 'pending')
                    <button name="decision" value="flag" class="rounded-md border border-amber-700 px-4 py-3 text-amber-900">Flag for investigation</button>
                @endif
                <button name="decision" value="revoke" class="rounded-md bg-rose-800 px-4 py-3 text-white">Confirm revocation</button>
            @endif
        </div>
    </form>
@endsection
