<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>تقرير الموارد البشرية {{ $from }} – {{ $to }}</title>
    <style>
        body { font-family: dejavusans, sans-serif; font-size: 9pt; color: #14202b; direction: rtl; }
        h1 { font-size: 14pt; color: #16324a; margin: 0 0 4px 0; }
        .meta { color: #566774; font-size: 8pt; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #16324a; color: #ffffff; padding: 4px; font-weight: bold; text-align: right; }
        td { border-bottom: 1px solid #cdd5db; padding: 4px; text-align: right; }
        tr:nth-child(even) td { background: #f5f7f9; }
        .ltr { direction: ltr; text-align: center; }
    </style>
</head>
<body>
    <h1>تقرير الموارد البشرية</h1>
    <div class="meta" dir="ltr">{{ $from }} – {{ $to }} · {{ $generatedAt }}</div>

    <table>
        <thead>
            <tr>
                <th>الرقم الوظيفي</th>
                <th>الاسم</th>
                <th>المسمى الوظيفي</th>
                <th>الإدارة</th>
                <th>القسم</th>
                <th>المجموعة</th>
                <th>نوع الدوام</th>
                <th>النداء اللاسلكي</th>
                <th>عدد النوبات</th>
                <th>أيام الإجازة</th>
                <th>ساعات الإضافي</th>
                <th>رصيد السنوية</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="ltr">{{ $row['employee_number'] }}</td>
                    <td>{{ $row['full_name'] }}</td>
                    <td>{{ $row['job_title'] }}</td>
                    <td>{{ $row['department'] }}</td>
                    <td>{{ $row['section'] }}</td>
                    <td>{{ $row['group'] }}</td>
                    <td>{{ $row['work_type'] }}</td>
                    <td class="ltr">{{ $row['call_sign'] }}</td>
                    <td class="ltr">{{ $row['shifts'] }}</td>
                    <td class="ltr">{{ $row['leave_days'] }}</td>
                    <td class="ltr">{{ $row['overtime_hours'] }}</td>
                    <td class="ltr">{{ $row['annual_balance'] }}</td>
                </tr>
            @empty
                <tr><td colspan="12">لا يوجد موظفون نشطون.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
