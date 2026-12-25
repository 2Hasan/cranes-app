<x-filament-panels::page>
    <section class="ui-panel">
        {{ $this->content }}
    </section>

    @php($report = $this->report())

    @if ($report === null)
        <p class="ui-muted">اختر موظفاً والفترة لعرض تقريره.</p>
    @else
        @php($summary = $report['summary'])

        <section class="ui-panel">
            <h2 class="ui-heading">{{ $report['employee']['name'] }}</h2>
            <p class="ui-muted">{{ collect([$report['employee']['number'], $report['employee']['job'], $report['employee']['department'], $report['employee']['group'], $report['employee']['workType']])->filter()->implode('، ') }}</p>

            <dl class="ui-figures">
                @foreach ([
                    'أيام العمل' => $summary['workDays'],
                    'عدد النوبات' => $summary['shifts'],
                    'ساعات العمل' => $summary['workHours'],
                    'ساعات العمل الإضافي' => $summary['overtimeHours'],
                    'مرات التغطية' => $summary['covers'],
                    'الإجازات السنوية (أيام)' => $summary['annualDays'],
                    'الإجازات المرضية (أيام)' => $summary['sickDays'],
                    'بقية الإجازات (أيام)' => $summary['otherLeaveDays'],
                    'الإجازات بالساعات' => $summary['hourlyLeaveHours'],
                    'النقاط المكتسبة' => $summary['pointsEarned'],
                    'المكافآت المعتمدة' => $summary['rewardsApproved'],
                ] as $label => $value)
                    <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                @endforeach
            </dl>
        </section>

        <div class="ui-pair">
            <section class="ui-panel">
                <h2 class="ui-heading">الأيام</h2>
                @if ($report['days'] === [])
                    <p class="ui-empty">لا توجد أيام مجدولة في هذه الفترة.</p>
                @else
                    <div class="ui-scroll">
                        <table class="ui-table">
                            <thead><tr><th>التاريخ</th><th>النوبة</th><th>الحالة</th></tr></thead>
                            <tbody>
                                @foreach ($report['days'] as $day)
                                    <tr><td>{{ \Carbon\CarbonImmutable::parse($day['date'])->locale('ar')->translatedFormat('l j/n/Y') }}</td><td>{{ $day['shift'] }}</td><td>{{ $day['status'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            <div class="ui-stack">
                <section class="ui-panel">
                    <h2 class="ui-heading">الإجازات</h2>
                    @forelse ($report['leaves'] as $leave)
                        <div class="ui-row">
                            <span class="ui-chip kind-leave">{{ $leave['type'] }}</span>
                            <span>{{ \Carbon\CarbonImmutable::parse($leave['from'])->format('j/n') }} – {{ \Carbon\CarbonImmutable::parse($leave['to'])->format('j/n/Y') }}</span>
                            <span class="ui-row-end"><span class="ui-muted">{{ \App\Models\LeaveRequest::length($leave['days'], $leave['hours']) }}</span> {{ $leave['status'] }}</span>
                        </div>
                    @empty
                        <p class="ui-empty">لا توجد إجازات في هذه الفترة.</p>
                    @endforelse
                </section>

                <section class="ui-panel">
                    <h2 class="ui-heading">سجل النداءات</h2>
                    @forelse ($report['callSigns'] as $sign)
                        <div class="ui-row"><span>{{ \Carbon\CarbonImmutable::parse($sign['date'])->format('j/n/Y') }}</span><b class="ui-row-end">{{ $sign['code'] }}</b></div>
                    @empty
                        <p class="ui-empty">لا توجد نداءات مُحتسبة في هذه الفترة.</p>
                    @endforelse
                </section>

                <section class="ui-panel">
                    <h2 class="ui-heading">المكافآت المعتمدة</h2>
                    @forelse ($report['rewards'] as $reward)
                        <div class="ui-row"><span>{{ $reward['rule'] }}</span><span class="ui-row-end ui-muted">{{ $reward['decided'] }}</span></div>
                    @empty
                        <p class="ui-empty">لا توجد مكافآت معتمدة في هذه الفترة.</p>
                    @endforelse
                </section>
            </div>
        </div>
    @endif
</x-filament-panels::page>
