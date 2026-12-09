<div class="sheet">
    <div class="head">
        <div class="day">{{ $sheet['weekday'] }}</div>
        <div class="date" dir="ltr">{{ $sheet['date'] }}</div>
        <div class="sup">{{ $sheet['supervisor_label'] }}: ____________</div>
    </div>

    @foreach ($sheet['shifts'] as $shift)
        <div class="shift">
            @if ($shift['group'] !== '')
                <div class="shift-group">{{ $shift['group'] }}</div>
            @endif
            <div class="shift-title">{{ $shift['name'] }} ({{ count($shift['people']) }})</div>
            @forelse ($shift['people'] as $person)
                <div class="row">
                    <span class="name">{{ $person['name'] }}</span>
                    <span class="meta">{{ $person['call_sign'] }} — {{ $person['group'] }}@if ($person['cover']) — <b>مكلّف بالتغطية</b>@endif</span>
                </div>
            @empty
                <div class="row muted">لا يوجد أحد على هذه النوبة.</div>
            @endforelse
        </div>
    @endforeach

    <div class="shift">
        <div class="shift-title">في إجازة ({{ count($sheet['leaves']) }})</div>
        @forelse ($sheet['leaves'] as $leave)
            <div class="row"><span class="name">{{ $leave['name'] }}</span><span class="meta">{{ $leave['type'] }}</span></div>
        @empty
            <div class="row muted">لا أحد في إجازة.</div>
        @endforelse
    </div>

    <div class="shift">
        <div class="shift-title">التغطيات ({{ count($sheet['covers']) }})</div>
        @forelse ($sheet['covers'] as $cover)
            <div class="row"><span class="name">{{ $cover['name'] }}</span><span class="meta">{{ $cover['shift'] }} — {{ $cover['group'] }}</span></div>
        @empty
            <div class="row muted">لا توجد تغطيات.</div>
        @endforelse
    </div>
</div>
