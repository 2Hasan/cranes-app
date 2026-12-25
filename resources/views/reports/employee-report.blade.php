<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>تقرير الموظف {{ $report['employee']['name'] }}</title>
    @include('reports.list-style')
</head>
<body>
    <div class="header">
        <h1>تقرير الموظف: {{ $report['employee']['name'] }}</h1>
        <div class="muted">{{ collect([
            'الرقم الوظيفي '.$report['employee']['number'], $report['employee']['job'], $report['employee']['department'], $report['employee']['group'], $report['employee']['workType'],
        ])->filter()->implode('، ') }}</div>
        <div class="muted">من <span dir="ltr">{{ \Carbon\CarbonImmutable::parse($report['period']['from'])->format('j/n/Y') }}</span> إلى <span dir="ltr">{{ \Carbon\CarbonImmutable::parse($report['period']['to'])->format('j/n/Y') }}</span> — تاريخ التقرير: <span dir="ltr">{{ $generatedAt }}</span></div>
    </div>

    @php($summary = $report['summary'])
    @php($items = [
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
    ])

    <h2>الملخص</h2>
    <table>
        <tbody>
            @foreach (array_chunk($items, 2, true) as $pair)
                <tr>
                    @foreach ($pair as $label => $value)
                        <td class="label">{{ $label }}</td>
                        <td class="number">{{ $value }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>الأيام</h2>
    <table>
        <thead>
            <tr>
                <th>التاريخ</th>
                <th>النوبة</th>
                <th>الحالة</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['days'] as $day)
                <tr>
                    <td class="number">{{ \Carbon\CarbonImmutable::parse($day['date'])->format('j/n/Y') }}</td>
                    <td>{{ $day['shift'] }}</td>
                    <td>{{ $day['status'] }}</td>
                </tr>
            @empty
                <tr><td colspan="3" class="empty">لا توجد أيام في هذه الفترة.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>الإجازات</h2>
    <table>
        <thead>
            <tr>
                <th>النوع</th>
                <th>من</th>
                <th>إلى</th>
                <th>الأيام</th>
                <th>الساعات</th>
                <th>الحالة</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['leaves'] as $leave)
                <tr>
                    <td>{{ $leave['type'] }}</td>
                    <td class="number">{{ \Carbon\CarbonImmutable::parse($leave['from'])->format('j/n/Y') }}</td>
                    <td class="number">{{ \Carbon\CarbonImmutable::parse($leave['to'])->format('j/n/Y') }}</td>
                    <td class="number">{{ $leave['days'] }}</td>
                    <td class="number">{{ $leave['hours'] ?? '—' }}</td>
                    <td>{{ $leave['status'] }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty">لا توجد إجازات في هذه الفترة.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>النداءات</h2>
    <table>
        <thead>
            <tr>
                <th>التاريخ</th>
                <th>النداء</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['callSigns'] as $sign)
                <tr>
                    <td class="number">{{ \Carbon\CarbonImmutable::parse($sign['date'])->format('j/n/Y') }}</td>
                    <td class="number">{{ $sign['code'] }}</td>
                </tr>
            @empty
                <tr><td colspan="2" class="empty">لا توجد نداءات في هذه الفترة.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>المكافآت المعتمدة</h2>
    <table>
        <thead>
            <tr>
                <th>المكافأة</th>
                <th>تاريخ الاعتماد</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['rewards'] as $reward)
                <tr>
                    <td>{{ $reward['rule'] }}</td>
                    <td class="number">{{ $reward['decided'] }}</td>
                </tr>
            @empty
                <tr><td colspan="2" class="empty">لا توجد مكافآت معتمدة في هذه الفترة.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
