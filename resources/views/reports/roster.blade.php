{{-- A short period writes each shift in full. A month would need lines too thin to read, so it uses codes and says what
     they mean. --}}
@php($full = count($grid['dates']) <= 10)
@php($colors = ['day' => '#fdf0c8', 'first_night' => '#dfe3fb', 'last_night' => '#cbd5e1', 'leave' => '#fbd9dc', 'absent' => '#f6c1c5'])
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>جدول النوبات</title>
    <style>
        body { font-family: dejavusans, sans-serif; font-size: 7.5pt; color: #14202b; direction: rtl; }
        .header { border-bottom: 3px solid #f2b705; padding-bottom: 6px; margin-bottom: 8px; }
        h1 { font-size: 15pt; margin: 0; color: #16324a; }
        .muted { color: #566774; font-size: 8.5pt; }
        .grid { width: 100%; border-collapse: collapse; }
        .grid th, .grid td { border: 1px solid #b8c2c9; padding: 3px 1px; text-align: center; vertical-align: middle; }
        .grid th { background: #e3e8eb; font-weight: bold; }
        .grid .day { font-size: 6pt; font-weight: normal; }
        .grid td.name { text-align: right; padding: 3px 5px; font-size: 8pt; }
        .grid td.group { background: #16324a; color: #ffffff; font-weight: bold; font-size: 9pt; }
        .grid td.leave { font-size: {{ $full ? '7pt' : '5pt' }}; }
        .legend { margin-top: 8px; color: #566774; font-size: 8pt; }
    </style>
</head>
<body>
    <div class="header">
        <h1>جدول النوبات</h1>
        <div class="muted">
            من {{ $roster->period_start->format('j/n/Y') }} إلى {{ $roster->period_end->format('j/n/Y') }}
            — الحالة: {{ $approved ? 'معتمد' : 'مسودة' }}
            — تاريخ الطباعة: <span dir="ltr">{{ $generatedAt }}</span>
        </div>
    </div>

    <table class="grid">
        <thead>
            <tr>
                <th style="width: 8mm"></th>
                <th style="width: 42mm">الموظف</th>
                @foreach ($grid['dates'] as $date)
                    @php($day = \Carbon\CarbonImmutable::parse($date))
                    <th>{{ $full ? $day->format('j/n') : $day->format('j') }}<br><span class="day">{{ $full ? $day->locale('ar')->translatedFormat('l') : mb_substr($day->locale('ar')->translatedFormat('l'), 2, 2) }}</span></th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($grid['groups'] as $group)
                @foreach ($group['rows'] as $row)
                    <tr>
                        <td class="group">{{ $group['letter'] }}</td>
                        <td class="name">{{ $row['name'] }}</td>
                        @foreach ($row['cells'] as $cell)
                            <td class="{{ $cell['kind'] ?? '' }}" style="background: {{ $colors[$cell['kind'] ?? ''] ?? '#ffffff' }}">{{ $cell === null ? '' : ($full ? $cell['label'] : $cell['short']) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>

    @unless ($full)
        <div class="legend">
            {{ collect($grid['groups'])->pluck('rows')->flatten(1)->pluck('cells')->flatten(1)->filter()
                ->reject(fn (array $cell): bool => $cell['kind'] === 'leave')
                ->unique('short')->map(fn (array $cell): string => $cell['short'].' '.$cell['label'])->implode('  |  ') }}
            — الإجازات مكتوبة بنوعها.
        </div>
    @endunless
</body>
</html>
