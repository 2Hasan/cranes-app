<x-filament-panels::page>
    <div class="max-w-md">
        {{ $this->content }}
    </div>
    <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead>
                <tr>
                    <th class="px-2 py-1 text-right">الرقم الوظيفي</th>
                    <th class="px-2 py-1 text-right">الاسم</th>
                    <th class="px-2 py-1 text-right">المسمى</th>
                    <th class="px-2 py-1 text-right">الإدارة</th>
                    <th class="px-2 py-1 text-right">المجموعة</th>
                    <th class="px-2 py-1 text-right">الدوام</th>
                    <th class="px-2 py-1 text-right">النداء اللاسلكي</th>
                    <th class="px-2 py-1 text-right">النوبات</th>
                    <th class="px-2 py-1 text-right">أيام الإجازة</th>
                    <th class="px-2 py-1 text-right">الإضافي (ساعات)</th>
                    <th class="px-2 py-1 text-right">رصيد السنوية</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->reportRows() as $row)
                    <tr class="border-t">
                        <td class="px-2 py-1" dir="ltr">{{ $row['employee_number'] }}</td>
                        <td class="px-2 py-1">{{ $row['full_name'] }}</td>
                        <td class="px-2 py-1">{{ $row['job_title'] }}</td>
                        <td class="px-2 py-1">{{ $row['department'] }}</td>
                        <td class="px-2 py-1">{{ $row['group'] }}</td>
                        <td class="px-2 py-1">{{ $row['work_type'] }}</td>
                        <td class="px-2 py-1">{{ $row['call_sign'] }}</td>
                        <td class="px-2 py-1" dir="ltr">{{ $row['shifts'] }}</td>
                        <td class="px-2 py-1" dir="ltr">{{ $row['leave_days'] }}</td>
                        <td class="px-2 py-1" dir="ltr">{{ $row['overtime_hours'] }}</td>
                        <td class="px-2 py-1" dir="ltr">{{ $row['annual_balance'] }}</td>
                    </tr>
                @empty
                    <tr><td class="px-2 py-3 text-gray-500" colspan="9">لا يوجد موظفون نشطون.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
