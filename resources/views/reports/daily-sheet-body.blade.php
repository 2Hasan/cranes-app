<div class="sheet">
    @include('reports.sheet-table', [
        'weekday' => $sheet['weekday'],
        'dateLabel' => \Carbon\CarbonImmutable::parse($sheet['date'])->format('j/n/Y'),
        'headers' => $sheet['shifts'],
        'lines' => $sheet['grid'],
        'interactive' => false,
    ])

    @if (collect($sheet['grid'])->flatten(1)->filter()->isEmpty())
        <p class="sheet-muted">لا يوجد أحد على الجدول.</p>
    @endif
</div>
