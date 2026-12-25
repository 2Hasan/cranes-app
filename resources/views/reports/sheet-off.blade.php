{{-- Those with no shift that day under the sheet, when asked for: a column for each group under each reason, four to a
     line. Needs: $off. --}}
@php($columnWidth = 100 / max(1, min(4, count($off))))

@foreach (array_chunk($off, 4) as $columns)
    <table class="sheet-table sheet-off" style="width: {{ round(count($columns) * $columnWidth, 3) }}%">
        <thead>
            <tr>
                @foreach ($columns as $column)
                    <th style="width: {{ round(82 / count($columns), 3) }}%">{{ $column['label'] }}</th>
                    <th class="group" style="width: {{ round(18 / count($columns), 3) }}%">{{ $column['groups'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach (\App\Services\SheetLayout::lines(array_column($columns, 'people'), 1) as $line)
                <tr>
                    @foreach ($line as $cell)
                        @include('reports.sheet-name', ['cell' => $cell, 'span' => 2])
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
@endforeach
