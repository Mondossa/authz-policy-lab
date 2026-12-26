<div class="grid gap-4 sm:grid-cols-3">
    <label class="grid gap-2 text-sm font-medium">
        Action
        <input name="action" value="{{ $policy?->action ?? 'write' }}" required maxlength="100" class="min-w-0 rounded-md border border-slate-300 px-3 py-2 font-mono">
    </label>
    <label class="grid gap-2 text-sm font-medium">
        Role
        <select name="role" class="min-w-0 rounded-md border border-slate-300 bg-white px-3 py-2">
            @foreach ($roles as $role)
                <option value="{{ $role->value }}" @selected(($policy?->role ?? \App\Enums\OrganizationRole::Member) === $role)>{{ str($role->value)->headline() }}</option>
            @endforeach
        </select>
    </label>
    <label class="grid gap-2 text-sm font-medium">
        Decision
        <select name="effect" class="min-w-0 rounded-md border border-slate-300 bg-white px-3 py-2">
            @foreach ($effects as $effect)
                <option value="{{ $effect->value }}" @selected(($policy?->effect ?? \App\Enums\PolicyEffect::Allow) === $effect)>{{ ucfirst($effect->value) }}</option>
            @endforeach
        </select>
    </label>
</div>
<details class="rounded-lg border border-stone-200 px-4 py-3" @if($policy?->environment || $policy?->starts_at || $policy?->ends_at || $policy?->owner_only) open @endif>
    <summary class="cursor-pointer text-sm font-medium">Policy conditions</summary>
    <div class="mt-4 grid gap-4 sm:grid-cols-3">
        <label class="grid gap-2 text-sm">
            Environment
            <input name="environment" value="{{ $policy?->environment }}" maxlength="255" placeholder="Any environment" class="min-w-0 rounded-md border border-slate-300 px-3 py-2">
        </label>
        <label class="grid gap-2 text-sm">
            Starts at (UTC)
            <input name="starts_at" value="{{ $policy?->starts_at?->utc()->format('Y-m-d\TH:i:s\Z') }}" placeholder="2026-12-25T09:00:00Z" class="min-w-0 rounded-md border border-slate-300 px-3 py-2 font-mono">
        </label>
        <label class="grid gap-2 text-sm">
            Ends at (UTC)
            <input name="ends_at" value="{{ $policy?->ends_at?->utc()->format('Y-m-d\TH:i:s\Z') }}" placeholder="2026-12-25T17:00:00Z" class="min-w-0 rounded-md border border-slate-300 px-3 py-2 font-mono">
        </label>
    </div>
    <label class="mt-4 flex items-center gap-2 text-sm">
        <input type="checkbox" name="owner_only" value="1" @checked($policy?->owner_only) class="accent-teal-800">
        Require ownership of the resource
    </label>
</details>
