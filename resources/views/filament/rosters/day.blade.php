@php($shownDay = \Carbon\CarbonImmutable::parse($day['date']))

@include('filament.rosters.editable-sheet', [
    'weekday' => $shownDay->locale('ar')->translatedFormat('l'),
    'dateLabel' => $shownDay->format('j/n/Y'),
    'headers' => array_map(fn (string $name): array => ['name' => $name, 'group' => $day['group']], $day['shifts']),
    'lines' => $day['lines'],
])
