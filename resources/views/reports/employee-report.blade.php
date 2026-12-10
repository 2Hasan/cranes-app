<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>تقرير الموظف {{ $report['employee']['name'] }}</title>
    <style>
        body { font-family: dejavusans, sans-serif; font-size: 9pt; color: #14202b; direction: rtl; }
        h1 { font-size: 14pt; color: #16324a; margin: 0 0 4px 0; }
        h2 { font-size: 10.5pt; color: #16324a; margin: 14px 0 6px 0; }
        .meta { color: #566774; font-size: 8pt; margin-bottom: 4px; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #16324a; color: #ffffff; padding: 4px; font-weight: bold; text-align: right; }
        td { border-bottom: 1px solid #cdd5db; padding: 4px; text-align: right; }
        tr:nth-child(even) td { background: #f5f7f9; }
        .ltr { direction: ltr; text-align: center; }
        .label { color: #566774; }
        .empty { color: #566774; padding: 6px 0; }
    </style>
</head>
<body>
    <h1>تقرير الموظف</h1>
    <div class="meta">
        {{ $report['employee']['name'] }} · {{ $report['employee']['number'] }}
        @if ($report['employee']['job'] !== '') · {{ $report['employee']['job'] }} @endif
        @if ($report['employee']['department'] !== '') · {{ $report['employee']['department'] }} @endif
        @if ($report['employee']['group'] !== '') · {{ $report['employee']['group'] }} @endif
        · {{ $report['employee']['workType'] }}
    </div>
    <div class="meta" dir="ltr">{{ $report['period']['from'] }} – {{ $report['period']['to'] }} · {{ $generatedAt }}</div>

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
                        <td class="ltr">{{ $value }}</td>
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
                    <td class="ltr">{{ $day['date'] }}</td>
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
                    <td class="ltr">{{ $leave['from'] }}</td>
                    <td class="ltr">{{ $leave['to'] }}</td>
                    <td class="ltr">{{ $leave['days'] }}</td>
                    <td class="ltr">{{ $leave['hours'] ?? '—' }}</td>
                    <td>{{ $leave['status'] === 'taken' ? 'مأخوذة' : 'معتمدة' }}</td>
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
                    <td class="ltr">{{ $sign['date'] }}</td>
                    <td class="ltr">{{ $sign['code'] }}</td>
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
                    <td class="ltr">{{ $reward['decided'] }}</td>
                </tr>
            @empty
                <tr><td colspan="2" class="empty">لا توجد مكافآت معتمدة في هذه الفترة.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
