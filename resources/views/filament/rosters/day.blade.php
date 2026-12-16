@php($shownDay = \Carbon\CarbonImmutable::parse($day['date']))

<div class="min-w-0 max-w-full space-y-1">
    @include('filament.rosters.editable-sheet', [
        'weekday' => $shownDay->locale('ar')->translatedFormat('l'),
        'dateLabel' => $shownDay->format('j/n/Y'),
        'headers' => array_map(fn (string $name, string $group): array => ['name' => $name, 'group' => $group], $day['shifts'], $day['groups']),
        'lines' => $day['lines'],
    ])

    @if ($day['rest'] !== [])
        <p class="flex flex-wrap gap-x-4 px-1 text-sm text-gray-600 dark:text-gray-400">
            @foreach ($day['rest'] as $rest)
                <span><span class="font-semibold">{{ $rest['label'] }}:</span> {{ $rest['groups'] }}</span>
            @endforeach
        </p>
    @endif
</div>
