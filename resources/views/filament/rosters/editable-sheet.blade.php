{{-- One day whose people are tapped to swap or move them: the sheet's tables on a wide screen, and a list per shift on
     a phone, so nothing needs sideways scrolling. Needs: $weekday, $dateLabel, $date, $headers (name, group and shift
     id), $lines, $away, $swapFirst. --}}
{{-- A picked person moves within their own day, to a column they are not already in. --}}
@php($onThisDay = $swapFirst !== null && collect($lines)->flatten(1)->concat(collect($away)->pluck('people')->flatten(1))->contains('entry_id', $swapFirst))
@php($shiftTargets = array_map(fn (array $header, int $column): ?array => $onThisDay && ! collect($lines)->pluck($column)->contains('entry_id', $swapFirst) ? ['date' => $date, 'shift' => $header['id'], 'off' => null] : null, $headers, array_keys($headers)))
@php($awayTargets = array_map(fn (array $column): ?array => $onThisDay && $column['label'] !== 'غياب' && ! in_array($swapFirst, array_column($column['people'], 'entry_id'), true) ? ['date' => $date, 'shift' => null, 'off' => $column['label']] : null, $away))

<div class="min-w-0 max-w-full rounded-xl bg-white p-3 text-gray-950 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10">
    <div class="hidden overflow-x-auto sm:block">
        @include('reports.sheet-style')

        <div style="min-width: 560px">
            @include('reports.sheet-table', ['interactive' => true, 'targets' => $shiftTargets])
            @include('reports.sheet-away', ['interactive' => true])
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
                'people' => collect($lines)->pluck($index)->filter(),
                'target' => $shiftTargets[$index],
            ])
        @endforeach

        @foreach ($away as $index => $column)
            @include('filament.rosters.phone-people', [
                'title' => $column['label'],
                'group' => $column['groups'],
                'people' => collect($column['people']),
                'target' => $awayTargets[$index],
            ])
        @endforeach
    </div>

    @if (collect($lines)->flatten(1)->filter()->isEmpty() && collect($away)->pluck('people')->flatten(1)->isEmpty())
        <p class="mt-2 text-sm text-gray-500">لا يوجد أحد على هذا اليوم.</p>
    @endif
</div>
