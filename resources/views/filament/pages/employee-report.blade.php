<x-filament-panels::page>
    <div class="max-w-2xl">
        {{ $this->content }}
    </div>

    @php($report = $this->report())

    @if ($report === null)
        <p class="text-gray-500">اختر موظفاً والفترة لعرض تقريره.</p>
    @else
        @php($summary = $report['summary'])

        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <h2 class="text-xl font-bold">{{ $report['employee']['name'] }}</h2>
                <p class="text-sm text-gray-500">
                    {{ $report['employee']['number'] }} · {{ $report['employee']['job'] }} · {{ $report['employee']['department'] }} · {{ $report['employee']['group'] }} · {{ $report['employee']['workType'] }}
                </p>
                <p class="text-sm text-gray-500" dir="ltr">{{ $report['period']['from'] }} – {{ $report['period']['to'] }}</p>
            </div>
            <button type="button" onclick="window.print()" class="rounded-lg bg-gray-900 px-4 py-2 text-sm text-white dark:bg-white dark:text-gray-900">طباعة</button>
        </div>

        <div class="grid grid-cols-2 gap-4 md:grid-cols-4">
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
                <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <div class="text-xs text-gray-500">{{ $label }}</div>
                    <div class="mt-1 text-xl font-bold" dir="ltr">{{ $value }}</div>
                </div>
            @endforeach
        </div>

        <div class="grid gap-6 lg:grid-cols-2">
            <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h3 class="mb-3 font-semibold">تفاصيل التواريخ</h3>
                <table class="min-w-full text-sm">
                    <thead><tr><th class="px-2 py-1 text-right">التاريخ</th><th class="px-2 py-1 text-right">النوبة</th><th class="px-2 py-1 text-right">الحالة</th></tr></thead>
                    <tbody>
                        @forelse ($report['days'] as $day)
                            <tr class="border-t"><td class="px-2 py-1" dir="ltr">{{ $day['date'] }}</td><td class="px-2 py-1">{{ $day['shift'] }}</td><td class="px-2 py-1">{{ $day['status'] }}</td></tr>
                        @empty
                            <tr><td class="px-2 py-3 text-gray-500" colspan="3">لا توجد أيام مجدولة في هذه الفترة.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>

            <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h3 class="mb-3 font-semibold">الإجازات</h3>
                <table class="min-w-full text-sm">
                    <thead><tr><th class="px-2 py-1 text-right">النوع</th><th class="px-2 py-1 text-right">من</th><th class="px-2 py-1 text-right">إلى</th><th class="px-2 py-1 text-right">المدة</th><th class="px-2 py-1 text-right">الحالة</th></tr></thead>
                    <tbody>
                        @forelse ($report['leaves'] as $leave)
                            <tr class="border-t">
                                <td class="px-2 py-1">{{ $leave['type'] }}</td>
                                <td class="px-2 py-1" dir="ltr">{{ $leave['from'] }}</td>
                                <td class="px-2 py-1" dir="ltr">{{ $leave['to'] }}</td>
                                <td class="px-2 py-1" dir="ltr">{{ $leave['hours'] !== null ? $leave['hours'].' ساعة' : $leave['days'].' يوم' }}</td>
                                <td class="px-2 py-1">{{ $leave['status'] === 'taken' ? 'تمت' : 'معتمدة' }}</td>
                            </tr>
                        @empty
                            <tr><td class="px-2 py-3 text-gray-500" colspan="5">لا توجد إجازات في هذه الفترة.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>

            <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h3 class="mb-3 font-semibold">سجل النداءات</h3>
                <table class="min-w-full text-sm">
                    <thead><tr><th class="px-2 py-1 text-right">التاريخ</th><th class="px-2 py-1 text-right">النداء</th></tr></thead>
                    <tbody>
                        @forelse ($report['callSigns'] as $sign)
                            <tr class="border-t"><td class="px-2 py-1" dir="ltr">{{ $sign['date'] }}</td><td class="px-2 py-1">{{ $sign['code'] }}</td></tr>
                        @empty
                            <tr><td class="px-2 py-3 text-gray-500" colspan="2">لا توجد نداءات مُحتسبة في هذه الفترة.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>

            <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h3 class="mb-3 font-semibold">المكافآت المعتمدة</h3>
                <table class="min-w-full text-sm">
                    <thead><tr><th class="px-2 py-1 text-right">المكافأة</th><th class="px-2 py-1 text-right">تاريخ الاعتماد</th></tr></thead>
                    <tbody>
                        @forelse ($report['rewards'] as $reward)
                            <tr class="border-t"><td class="px-2 py-1">{{ $reward['rule'] }}</td><td class="px-2 py-1" dir="ltr">{{ $reward['decided'] }}</td></tr>
                        @empty
                            <tr><td class="px-2 py-3 text-gray-500" colspan="2">لا توجد مكافآت معتمدة في هذه الفترة.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>
        </div>
    @endif
</x-filament-panels::page>
