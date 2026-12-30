{{-- The duties of one day: a table for each shift with a line for each person, and the code of the form under the last.
     Needs: $sheet (a day of DutySheet). Takes $size (see duty-style) and $withFooter, true where the page has none. The
     widths are given twice, since browsers read them from the columns and the PDF maker from the cells. --}}
@php($widths = ['number' => '6%', 'rank' => '6%', 'name' => '18%', 'phone' => '10%', 'username' => '11%', 'vehicle' => '11%', 'street' => '38%'])
@php($shifts = $sheet['has_roster'] ? $sheet['shifts'] : [['name' => null, 'people' => []]])

<div class="sheet">
    @foreach ($shifts as $shift)
        <table class="duty-table {{ $loop->first ? '' : 'duty-next' }}">
            <colgroup>
                @foreach ($widths as $width)
                    <col style="width: {{ $width }}">
                @endforeach
            </colgroup>
            @if ($loop->first)
                <tr><th colspan="7">جدول الرافعات يوم {{ $sheet['weekday'] }} الموافق <bdi dir="ltr">{{ $sheet['date'] }}</bdi></th></tr>
            @endif

            @if ($shift['name'] === null)
                <tr><td colspan="7">لا يوجد جدول معتمد لهذا اليوم.</td></tr>
            @else
                <tr><th colspan="7">نوبة {{ $shift['name'] }}</th></tr>
                @forelse ($shift['people'] as $person)
                    <tr>
                        @foreach (['number', 'rank', 'name', 'phone', 'username', 'vehicle'] as $field)
                            <td style="width: {{ $widths[$field] }}" @if (in_array($field, ['number', 'phone', 'username'], true)) dir="ltr" @endif>{{ $person[$field] }}</td>
                        @endforeach
                        <td class="{{ $person['note'] === null ? '' : 'noted' }}" style="width: {{ $widths['street'] }}">{{ $person['street'] }}@if ($person['note'] !== null)<br><span style="font-size: {{ 12 * ($size ?? 1) }}px">{!! nl2br(e($person['note'])) !!}</span>@endif</td>
                    </tr>
                @empty
                    <tr>
                        @foreach ($widths as $width)
                            <td style="width: {{ $width }}">&nbsp;</td>
                        @endforeach
                    </tr>
                @endforelse
            @endif

            @if ($loop->last)
                <tr><td class="duty-code" colspan="7" dir="ltr">{{ \App\Services\SheetLayout::DUTY_FORM }}</td></tr>
            @endif
        </table>
    @endforeach

    @if ($withFooter ?? false)
        @include('reports.duty-footer')
    @endif
</div>
