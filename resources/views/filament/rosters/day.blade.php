@php($shownDay = \Carbon\CarbonImmutable::parse($day['date']))

<div class="min-w-0 max-w-full">
    @include('filament.rosters.editable-sheet', [
        'weekday' => $shownDay->locale('ar')->translatedFormat('l'),
        'dateLabel' => $shownDay->format('j/n/Y'),
        'date' => $day['date'],
        'headers' => array_map(fn (string $name, string $group, int $id): array => ['name' => $name, 'group' => $group, 'id' => $id], $day['shifts'], $day['groups'], $day['shift_ids']),
        'lines' => $day['lines'],
        'away' => $day['away'],
    ])
</div>
