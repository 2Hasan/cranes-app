{{-- One column of a day on a phone: its title and a full-width button per person. Needs: $title, $group, $people,
     $swapFirst, and $target (where a picked person is moved to from here, or null). --}}
<div>
    <div class="flex items-center justify-between rounded-md bg-gray-200 px-3 py-1.5 text-sm font-bold">
        <span>{{ $title }}</span>
        <span class="text-red-600">{{ $group }}</span>
    </div>

    @forelse ($people as $cell)
        <button type="button" @disabled($cell['entry_id'] === null) wire:click="clickCell({{ $cell['entry_id'] ?? 0 }})"
            class="flex min-h-11 w-full items-center justify-between gap-3 border-b border-gray-200 px-3 py-2 text-start {{ $cell['entry_id'] !== null && $swapFirst === $cell['entry_id'] ? 'rounded-md bg-amber-100 ring-2 ring-amber-500' : '' }}">
            <span>{{ $cell['name'] }}@if ($cell['cover']) <span class="text-xs text-gray-500">تغطية</span>@endif</span>
            <span class="shrink-0 font-bold text-red-600">{{ $cell['code'] }}</span>
        </button>
    @empty
        <p class="px-3 py-2 text-sm text-gray-500">لا أحد</p>
    @endforelse

    @if ($swapFirst !== null && $target !== null)
        <button type="button" wire:click="moveHere(@js($target['date']), @js($target['shift']), @js($target['off']))"
            class="mt-1 flex min-h-11 w-full items-center justify-center rounded-md border-2 border-dashed border-amber-500 text-sm font-semibold text-amber-700">
            انقل هنا
        </button>
    @endif
</div>
