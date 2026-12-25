{{-- Those with no shift that day, one column for each reason, under the sheet when asked for. Needs: $off. --}}
@php($columnWidth = 100 / max(1, count($off)))

<table class="sheet-table sheet-off">
    <thead>
        <tr>
            @foreach ($off as $column)
                <th style="width: {{ round($columnWidth * 0.82, 3) }}%">{{ $column['title'] }}</th>
                <th class="group" style="width: {{ round($columnWidth * 0.18, 3) }}%">{{ $column['groups'] }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @foreach (\App\Services\SheetLayout::lines(array_column($off, 'people'), 1) as $line)
            <tr>
                @foreach ($line as $cell)
                    <td class="name" colspan="2">{{ $cell['name'] ?? '' }}</td>
                @endforeach
            </tr>
        @endforeach
    </tbody>
</table>
