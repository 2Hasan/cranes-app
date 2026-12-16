{{-- The day sheet's table, shared by the shared sheet, its PDF and the roster's day view.
     Needs: $headers (a name and group per shift, or a title for another kind of column), $lines, $interactive (true
     lets the cells be clicked). $weekday and $dateLabel head it unless $showDay is false. With a person picked,
     $targets says where each column's empty cells move them (date, shift and off), or null for nowhere. --}}
@php($shiftWidth = 100 / max(1, count($headers)))
@php($picking = $interactive && ($swapFirst ?? null) !== null && array_filter($targets ?? []) !== [])
@php($moveTo = $picking ? $targets : [])
@php($offered = [])

@if ($showDay ?? true)
    <table class="sheet-table">
        <tr>
            <td class="label" style="width: 11%">اليوم</td>
            <td class="value" style="width: 24%">{{ $weekday }}</td>
            <td class="label" style="width: 22%">التاريخ</td>
            <td class="value" style="width: 43%">{{ $dateLabel }}</td>
        </tr>
    </table>
@endif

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
                <th class="name">{{ $header['title'] ?? 'نوبة '.$header['name'] }}</th>
                <th class="group">{{ str_replace('المجموعة ', '', $header['group']) }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        {{-- While picking, one more line leaves every column somewhere empty to move to. --}}
        @foreach ($picking ? [...$lines, array_fill(0, count($headers), null)] : $lines as $line)
            <tr>
                @foreach ($line as $column => $cell)
                    @if ($cell === null && ($moveTo[$column] ?? null) !== null)
                        <td class="name" colspan="2">
                            <button type="button" class="move" wire:click="moveHere(@js($moveTo[$column]['date']), @js($moveTo[$column]['shift']), @js($moveTo[$column]['off']))">{{ in_array($column, $offered, true) ? ' ' : 'انقل هنا' }}</button>
                        </td>
                        @php($offered[] = $column)
                    @elseif ($cell === null)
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
