<x-filament-panels::page>
    <section class="ui-panel">
        {{ $this->content }}
    </section>

    @php($rows = $this->reportRows())

    <section class="ui-panel">
        @if (count($rows) === 0)
            <p class="ui-empty">لا يوجد موظفون نشطون.</p>
        @else
            <div class="ui-scroll">
                <table class="ui-table has-names">
                    <thead>
                        <tr>
                            <th>الاسم</th><th>الرقم الوظيفي</th><th>المسمى</th><th>الإدارة</th><th>المجموعة</th><th>الدوام</th>
                            <th>النداء اللاسلكي</th><th>النوبات</th><th>أيام الإجازة</th><th>الإضافي (ساعات)</th><th>رصيد السنوية</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <th scope="row">{{ $row['full_name'] }}</th>
                                <td>{{ $row['employee_number'] }}</td>
                                <td>{{ $row['job_title'] }}</td>
                                <td>{{ $row['department'] }}</td>
                                <td>{{ $row['group'] }}</td>
                                <td>{{ $row['work_type'] }}</td>
                                <td>{{ $row['call_sign'] }}</td>
                                <td>{{ $row['shifts'] }}</td>
                                <td>{{ $row['leave_days'] }}</td>
                                <td>{{ $row['overtime_hours'] }}</td>
                                <td>{{ $row['annual_balance'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</x-filament-panels::page>
