{{-- The day's sheet as it is printed: the day and date, then a name and a call-sign column for each shift under its
     group's letter, and those on leave under a blank line with the type of leave. Needs: $sheet (a day of DailySheet).
     Only inline sizes here: the PDF, the picture and the page all use it. --}}
@php($shiftWidth = 100 / max(1, count($sheet['shifts'])))

<table class="sheet-table sheet-head">
    <tr>
        <td class="label" style="width: 11%">اليوم</td>
        <td class="value" style="width: 24%">{{ $sheet['weekday'] }}</td>
        <td class="label" style="width: 22%">التاريخ</td>
        <td class="value" style="width: 43%">{{ $sheet['date_label'] }}</td>
    </tr>
</table>

<table class="sheet-table">
    <colgroup>
        @foreach ($sheet['shifts'] as $shift)
            <col style="width: {{ round($shiftWidth * 0.64, 3) }}%">
            <col style="width: {{ round($shiftWidth * 0.36, 3) }}%">
        @endforeach
    </colgroup>
    <thead>
        <tr>
            @foreach ($sheet['shifts'] as $shift)
                <th class="name">نوبة {{ $shift['name'] }}</th>
                <th class="group">{{ $shift['groups'] }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @foreach ($sheet['lines'] as $line)
            <tr>
                @foreach ($line as $cell)
                    <td class="name">{{ $cell['name'] ?? '' }}@if ($cell['cover'] ?? false) <span class="tag">تغطية</span>@endif</td>
                    <td class="{{ in_array($cell['kind'] ?? '', ['leave', 'absent'], true) ? 'code reason' : 'code' }}">{{ $cell['code'] ?? '' }}</td>
                @endforeach
            </tr>
        @endforeach
    </tbody>
</table>
