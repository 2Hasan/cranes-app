<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>تقرير الموارد البشرية {{ $from }} – {{ $to }}</title>
    @include('reports.list-style')
</head>
<body>
    <div class="header">
        <h1>تقرير الموارد البشرية</h1>
        <div class="muted">من <span dir="ltr">{{ $from }}</span> إلى <span dir="ltr">{{ $to }}</span> — تاريخ التقرير: <span dir="ltr">{{ $generatedAt }}</span></div>
    </div>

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
                <th>ساعات العمل الإضافي</th>
                <th>رصيد السنوية</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="number">{{ $row['employee_number'] }}</td>
                    <td>{{ $row['full_name'] }}</td>
                    <td>{{ $row['job_title'] }}</td>
                    <td>{{ $row['department'] }}</td>
                    <td>{{ $row['section'] }}</td>
                    <td>{{ $row['group'] }}</td>
                    <td>{{ $row['work_type'] }}</td>
                    <td class="number">{{ $row['call_sign'] }}</td>
                    <td class="number">{{ $row['shifts'] }}</td>
                    <td class="number">{{ $row['leave_days'] }}</td>
                    <td class="number">{{ $row['overtime_hours'] }}</td>
                    <td class="number">{{ $row['annual_balance'] }}</td>
                </tr>
            @empty
                <tr><td colspan="12">لا يوجد موظفون نشطون.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
