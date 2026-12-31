{{-- The day's sheet as it is printed: the day and date, then for each shift a column of names, one of their groups'
     letters and one of call signs, and those on leave under a blank line with the type of leave. Needs: $sheet (a day of
     DailySheet). Only inline sizes here: the PDF, the picture and the page all use it. The widths are given twice, since
     browsers read them from the columns and the PDF maker from the cells. With an extra shift the names take some of the
     room of the call signs. --}}
@php($shares = count($sheet['shifts']) > 3 ? ['name' => 70, 'letter' => 10.5, 'code' => 19.5] : ['name' => 56, 'letter' => 12, 'code' => 32])
@php($widths = array_map(fn (float $share): string => round($share / max(1, count($sheet['shifts'])), 3).'%', $shares))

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
            @foreach ($widths as $width)
                <col style="width: {{ $width }}">
            @endforeach
        @endforeach
    </colgroup>
    <thead>
        <tr>
            @foreach ($sheet['shifts'] as $shift)
                <th class="name" colspan="3">نوبة {{ $shift['name'] }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @foreach ($sheet['lines'] as $line)
            <tr>
                @foreach ($line as $cell)
                    @include('reports.sheet-name', ['cell' => $cell, 'width' => $widths['name']])
                    <td class="letter" style="width: {{ $widths['letter'] }}">{{ $cell['group'] ?? '' }}</td>
                    <td class="{{ in_array($cell['kind'] ?? '', ['leave', 'absent'], true) ? 'code reason' : 'code' }}" style="width: {{ $widths['code'] }}">{{ $cell['code'] ?? '' }}</td>
                @endforeach
            </tr>
        @endforeach
    </tbody>
</table>
