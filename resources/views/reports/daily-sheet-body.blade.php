{{-- One day's sheet. Needs: $sheet, and $withOff (true also lists those on rest). --}}
<div class="sheet">
    @include('reports.sheet-table')

    @if ($withOff ?? false)
        @include('reports.sheet-off', ['off' => $sheet['off']])
    @endif
</div>
