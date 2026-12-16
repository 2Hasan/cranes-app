{{-- The day sheet's table, shared by the shared sheet, its PDF and the roster's day view.
     Needs: $weekday, $dateLabel, $headers (name and group per shift), $lines, $interactive (true lets the cells be clicked). --}}
@php($shiftWidth = 100 / max(1, count($headers)))

<table class="sheet-table">
    <tr>
        <td class="label" style="width: 11%">اليوم</td>
        <td class="value" style="width: 24%">{{ $weekday }}</td>
        <td class="label" style="width: 22%">التاريخ</td>
        <td class="value" style="width: 43%">{{ $dateLabel }}</td>
    </tr>
</table>

<table class="sheet-table">
    <colgroup>
        @foreach ($headers as $header)
            <col style="width: {{ round($shiftWidth * 2 / 3, 3) }}%">
            <col style="width: {{ round($shiftWidth / 3, 3) }}%">
        @endforeach
    </colgroup>
    <thead>
        <tr>
            @foreach ($headers as $header)
                <th class="name">نوبة {{ $header['name'] }}</th>
                <th class="group">{{ str_replace('المجموعة ', '', $header['group']) }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @foreach ($lines as $line)
            <tr>
                @foreach ($line as $cell)
                    @if ($cell === null)
                        <td class="name"></td>
                        <td class="code"></td>
                    @elseif ($interactive && $cell['entry_id'] !== null)
                        <td class="name">
                            <button type="button" class="{{ $swapFirst === $cell['entry_id'] ? 'selected' : '' }}" wire:click="clickCell({{ $cell['entry_id'] }})">{{ $cell['name'] }}</button>
                            @if ($cell['cover'])<span class="tag">تغطية</span>@endif
                        </td>
                        <td class="code">
                            <button type="button" class="code {{ $swapFirst === $cell['entry_id'] ? 'selected' : '' }}" wire:click="clickCell({{ $cell['entry_id'] }})">{{ $cell['code'] }}</button>
                        </td>
                    @else
                        <td class="name">{{ $cell['name'] }}@if ($cell['cover'])<span class="tag">تغطية</span>@endif</td>
                        <td class="code">{{ $cell['code'] }}</td>
                    @endif
                @endforeach
            </tr>
        @endforeach
    </tbody>
</table>
