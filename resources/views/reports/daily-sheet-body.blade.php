<div class="sheet">
    <div class="top">
        <span>اليوم: <b>{{ $sheet['weekday'] }}</b></span>
        <span>التاريخ: <b dir="ltr">{{ $sheet['date'] }}</b></span>
        <span>{{ $sheet['supervisor_label'] }}: ____________</span>
    </div>

    <table class="grid">
        <thead>
            <tr>
                @foreach ($sheet['shifts'] as $shift)
                    <th class="shift-name">{{ $shift['name'] }}</th>
                    <th class="code">{{ str_replace('المجموعة ', '', $shift['group']) }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($sheet['grid'] as $line)
                <tr>
                    @foreach ($line as $cell)
                        @if ($cell === null)
                            <td></td>
                            <td></td>
                        @else
                            <td class="name{{ $cell['leave'] ? ' leave' : '' }}">{{ $cell['name'] }}@if ($cell['cover'])<span class="tag">تغطية</span>@endif</td>
                            <td class="code{{ $cell['leave'] ? ' leave' : '' }}">{{ $cell['code'] }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td class="muted" colspan="{{ count($sheet['shifts']) * 2 }}">لا يوجد أحد على الجدول.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="covers">
        <div class="covers-title">التغطيات ({{ count($sheet['covers']) }})</div>
        @forelse ($sheet['covers'] as $cover)
            <div class="cover-row"><span class="name">{{ $cover['name'] }}</span> <span class="meta">{{ $cover['shift'] }} — {{ $cover['group'] }}</span></div>
        @empty
            <div class="muted">لا توجد تغطيات.</div>
        @endforelse
    </div>
</div>
