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

    @if ($sheet['supervisor_label'] !== '')
        <div class="sheet-supervisor">{{ $sheet['supervisor_label'] }}: ____________</div>
    @endif

    <div class="sheet-covers">
        <div class="sheet-covers-title">التغطيات ({{ count($sheet['covers']) }})</div>
        @forelse ($sheet['covers'] as $cover)
            <div class="sheet-cover-row"><span>{{ $cover['name'] }}</span> <span class="sheet-meta">{{ $cover['shift'] }} — {{ $cover['group'] }}</span></div>
        @empty
            <div class="sheet-muted">لا توجد تغطيات.</div>
        @endforelse
    </div>
</div>
