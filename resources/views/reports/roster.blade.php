@php($manyGroups = count(array_unique(array_column($grid['rows'], 'group'))) > 1)
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>جدول النوبات {{ $manyGroups ? '' : $version->roster->group->name }}</title>
    <style>
        body { font-family: dejavusans, sans-serif; font-size: 8pt; color: #14202b; direction: rtl; }
        .header { border-bottom: 3px solid #f2b705; padding-bottom: 6px; margin-bottom: 8px; }
        h1 { font-size: 15pt; margin: 0; color: #16324a; }
        .muted { color: #566774; font-size: 8.5pt; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #cdd5db; padding: 3px 4px; text-align: center; vertical-align: middle; }
        th { background: #e3e8eb; font-weight: bold; }
        td.name { text-align: right; width: 22%; }
        .off { color: #566774; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $manyGroups ? 'جدول النوبات' : 'جدول '.$version->roster->group->name }}</h1>
        <div class="muted">
            من <span dir="ltr">{{ $version->roster->period_start->format('Y-m-d') }}</span>
            إلى <span dir="ltr">{{ $version->roster->period_end->format('Y-m-d') }}</span>
            {{-- With several groups each has its own version, so none is named. --}}
            @unless ($manyGroups)
                — الإصدار <span dir="ltr">{{ $version->version_no }}</span>
                — الحالة: {{ $version->isApproved() ? 'معتمد' : 'مسودة' }}
            @endunless
            — تاريخ الطباعة: <span dir="ltr">{{ $generatedAt }}</span>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                @if ($manyGroups)
                    <th>المجموعة</th>
                @endif
                <th>الموظف</th>
                <th>الرقم الوظيفي</th>
                @foreach ($grid['dates'] as $date)
                    <th dir="ltr">{{ \Illuminate\Support\Carbon::parse($date)->format('d') }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($grid['rows'] as $row)
                <tr>
                    @if ($manyGroups)
                        <td>{{ $row['group'] }}</td>
                    @endif
                    <td class="name">{{ $row['name'] }}</td>
                    <td dir="ltr">{{ $row['number'] }}</td>
                    @foreach ($row['cells'] as $cell)
                        <td class="{{ $cell === '' || $cell === 'راحة' ? 'off' : '' }}">{{ $cell }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
