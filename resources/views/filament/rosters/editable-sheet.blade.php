{{-- One day whose people are tapped to swap them: the sheet's table on a wide screen, and a list per shift on a phone,
     so nothing needs sideways scrolling. Needs: $weekday, $dateLabel, $headers, $lines, $swapFirst. --}}
@php($awayCodes = ['إجازة', 'غياب'])
@php($away = collect($lines)->flatten(1)->filter(fn (?array $cell): bool => $cell !== null && in_array($cell['code'], $awayCodes, true)))

<div class="min-w-0 max-w-full rounded-xl bg-white p-3 text-gray-950 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10">
    <div class="hidden overflow-x-auto sm:block">
        @include('reports.sheet-style')

        <div style="min-width: 560px">
            @include('reports.sheet-table', ['interactive' => true])
        </div>
    </div>

    <div class="space-y-3 sm:hidden">
        <div class="flex items-center justify-between border-b border-gray-300 pb-2 font-bold">
            <span>{{ $weekday }}</span>
            <span>{{ $dateLabel }}</span>
        </div>

        @foreach ($headers as $index => $header)
            @include('filament.rosters.phone-people', [
                'title' => 'نوبة '.$header['name'],
                'group' => str_replace('المجموعة ', '', $header['group']),
                'people' => collect($lines)->pluck($index)->filter(fn (?array $cell): bool => $cell !== null && ! in_array($cell['code'], $awayCodes, true)),
            ])
        @endforeach

        @if ($away->isNotEmpty())
            @include('filament.rosters.phone-people', ['title' => 'إجازة وغياب', 'group' => '', 'people' => $away])
        @endif
    </div>

    @if (collect($lines)->flatten(1)->filter()->isEmpty())
        <p class="mt-2 text-sm text-gray-500">لا يوجد أحد على هذا اليوم.</p>
    @endif
</div>
