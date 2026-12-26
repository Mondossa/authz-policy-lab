<ul aria-label="Policy decisions" class="flex flex-wrap gap-2">
    @foreach ($access as $permission => $granted)
        <li class="rounded-md border px-2.5 py-1 text-xs font-semibold {{ $granted ? 'border-teal-300 bg-teal-50 text-teal-950' : 'border-rose-300 bg-rose-50 text-rose-950' }}">
            {{ ucfirst($permission) }} {{ $granted ? 'allowed' : 'denied' }}
        </li>
    @endforeach
</ul>
