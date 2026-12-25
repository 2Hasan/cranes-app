<x-filament-panels::page>
    @php($summary = $this->portalSummary())
    @php($days = collect($summary['schedule'])->groupBy('date'))
    @php($today = $days->get(now()->toDateString())?->first())

    <div class="ui-split">
        <div class="ui-stack">
            <section class="ui-today kind-{{ $today['kind'] ?? 'off' }}">
                <p>اليوم، {{ now()->locale('ar')->translatedFormat('l') }} {{ now()->format('j/n') }}</p>
                <h2>{{ $today === null ? 'لا يوجد جدول معتمد لهذا اليوم' : ($today['time'] === null ? $today['label'] : 'نوبة '.$today['label']) }}</h2>
                @if ($today !== null && $today['time'] !== null)
                    <p><b dir="ltr">{{ $today['time'] }}</b>@if ($today['call_sign'] !== null)، النداء <b>{{ $today['call_sign'] }}</b>@endif @if ($today['cover'])، تغطية @endif</p>
                @endif
            </section>

            <section class="ui-panel">
                <h3 class="ui-heading">جدولي للأيام القادمة</h3>
                @forelse ($days->except(now()->toDateString())->flatten(1) as $day)
                    <div class="ui-shift">
                        <span><b>{{ $day['weekday'] }}</b> <span class="ui-muted">{{ \Carbon\CarbonImmutable::parse($day['date'])->format('j/n') }}</span></span>
                        <span><span class="ui-chip kind-{{ $day['kind'] }}">{{ $day['label'] }}</span>@if ($day['cover']) <span class="ui-muted">تغطية</span>@endif</span>
                        <span class="ui-shift-time" dir="ltr">{{ $day['time'] }}</span>
                        <b class="ui-shift-sign">{{ $day['call_sign'] }}</b>
                    </div>
                @empty
                    <p class="ui-empty">لا يوجد جدول معتمد للأيام القادمة.</p>
                @endforelse
            </section>
        </div>

        <div class="ui-stack">
            <section class="ui-panel">
                <h3 class="ui-heading">رصيد الإجازات</h3>
                @forelse ($summary['balances'] as $name => $balance)
                    <div class="ui-row"><span>{{ $name }}</span><span class="ui-row-end"><b>{{ \App\Services\ArabicCount::days($balance) }}</b></span></div>
                @empty
                    <p class="ui-empty">لا توجد أرصدة إجازات.</p>
                @endforelse
            </section>

            <section class="ui-panel">
                <h3 class="ui-heading">طلبات الإجازة</h3>
                @forelse ($summary['leaves'] as $leave)
                    <div class="ui-row">
                        <span><b>{{ $leave->leaveType->label() }}</b>
                            <span class="ui-muted">{{ $leave->starts_on->format('j/n') }}@if (! $leave->starts_on->isSameDay($leave->ends_on)) – {{ $leave->ends_on->format('j/n/Y') }}@endif</span></span>
                        <span class="ui-row-end"><x-filament::badge :color="\App\Models\LeaveRequest::statusColor($leave->status)">{{ \App\Models\LeaveRequest::statusLabel($leave->status) }}</x-filament::badge></span>
                    </div>
                @empty
                    <p class="ui-empty">لا توجد طلبات. لتقديم طلب اضغط «طلب إجازة».</p>
                @endforelse
            </section>

            <section class="ui-panel">
                <h3 class="ui-heading">النقاط والمكافآت</h3>
                <div class="ui-row"><span>الرصيد</span><span class="ui-row-end"><b dir="ltr">{{ $summary['points']['balance'] }}</b></span></div>
                <div class="ui-row"><span>المكتسبة</span><span class="ui-row-end"><b dir="ltr">{{ $summary['points']['earned'] }}</b></span></div>
                <div class="ui-row"><span>المستبدلة</span><span class="ui-row-end"><b dir="ltr">{{ $summary['points']['redeemed'] }}</b></span></div>
                @foreach ($summary['claims'] as $claim)
                    <div class="ui-row"><span>{{ $claim->rule->name }}</span><span class="ui-row-end"><x-filament::badge :color="\App\Models\PointClaim::statusColor($claim->status)">{{ \App\Models\PointClaim::statusLabel($claim->status) }}</x-filament::badge></span></div>
                @endforeach
            </section>
        </div>
    </div>
</x-filament-panels::page>
