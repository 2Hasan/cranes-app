@php($shownDay = \Carbon\CarbonImmutable::parse($day['date']))
@php($headers = array_map(fn (string $name): array => ['name' => $name, 'group' => $day['group']], $day['shifts']))

<div class="min-w-0 max-w-full overflow-x-auto rounded-xl bg-white p-3 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10">
    @include('reports.sheet-style')

    <div style="min-width: 560px">
        @include('reports.sheet-table', [
            'weekday' => $shownDay->locale('ar')->translatedFormat('l'),
            'dateLabel' => $shownDay->format('j/n/Y'),
            'headers' => $headers,
            'lines' => $day['lines'],
            'interactive' => true,
        ])
    </div>

    @if (collect($day['lines'])->flatten(1)->filter()->isEmpty())
        <p class="mt-2 text-sm text-gray-500">لا يوجد أحد على هذا اليوم.</p>
    @endif
</div>
