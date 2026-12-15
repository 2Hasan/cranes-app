<x-filament-panels::page>
    @php($data = $this->getDashboard())

    <div class="grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-6">
        @foreach ([
            'الرصيد الحالي' => $data['summary']['balance'],
            'المكتسبة هذا الشهر' => $data['summary']['earnedThisMonth'],
            'المستبدلة' => $data['summary']['usedTotal'],
            'إضافات بانتظار الاعتماد' => $data['summary']['earningsWaiting'],
            'مكافآت بانتظار الاعتماد' => $data['summary']['rewardsWaiting'],
            'مكافآت معتمدة' => $data['summary']['rewardsApproved'],
        ] as $label => $value)
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="text-sm text-gray-500">{{ $label }}</div>
                <div class="mt-1 text-2xl font-bold" dir="ltr">{{ number_format($value) }}</div>
            </div>
        @endforeach
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <h3 class="mb-3 font-semibold">أعلى الموظفين نقاطاً</h3>
            <table class="min-w-full text-sm">
                <thead><tr><th class="px-2 py-1 text-right">الموظف</th><th class="px-2 py-1 text-right">النقاط</th></tr></thead>
                <tbody>
                    @forelse ($data['top'] as $row)
                        <tr class="border-t"><td class="px-2 py-1">{{ $row['name'] }}</td><td class="px-2 py-1" dir="ltr">{{ number_format($row['points']) }}</td></tr>
                    @empty
                        <tr><td class="px-2 py-3 text-gray-500" colspan="2">لا توجد نقاط معتمدة بعد.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <h3 class="mb-3 font-semibold">مجموع نقاط كل مجموعة</h3>
            <table class="min-w-full text-sm">
                <thead><tr><th class="px-2 py-1 text-right">المجموعة</th><th class="px-2 py-1 text-right">النقاط</th></tr></thead>
                <tbody>
                    @forelse ($data['groups'] as $row)
                        <tr class="border-t"><td class="px-2 py-1">{{ $row['name'] }}</td><td class="px-2 py-1" dir="ltr">{{ number_format($row['points']) }}</td></tr>
                    @empty
                        <tr><td class="px-2 py-3 text-gray-500" colspan="2">لا توجد مجموعات نشطة.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <h3 class="mb-3 font-semibold">الموظفون القريبون من المكافأة</h3>
            <table class="min-w-full text-sm">
                <thead><tr><th class="px-2 py-1 text-right">الموظف</th><th class="px-2 py-1 text-right">الرصيد</th><th class="px-2 py-1 text-right">المكافأة</th><th class="px-2 py-1 text-right">ينقص</th></tr></thead>
                <tbody>
                    @forelse ($data['near'] as $row)
                        <tr class="border-t">
                            <td class="px-2 py-1">{{ $row['name'] }}</td>
                            <td class="px-2 py-1" dir="ltr">{{ number_format($row['balance']) }}</td>
                            <td class="px-2 py-1">{{ $row['rule'] }}</td>
                            <td class="px-2 py-1" dir="ltr">{{ number_format($row['missing']) }}</td>
                        </tr>
                    @empty
                        <tr><td class="px-2 py-3 text-gray-500" colspan="4">لا يوجد موظفون قريبون من مكافأة.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <h3 class="mb-3 font-semibold">المكافآت المستحقة وغير المعتمدة</h3>
            <table class="min-w-full text-sm">
                <thead><tr><th class="px-2 py-1 text-right">الموظف</th><th class="px-2 py-1 text-right">المكافأة</th><th class="px-2 py-1 text-right">الحالة</th></tr></thead>
                <tbody>
                    @forelse ($data['pendingClaims'] as $row)
                        <tr class="border-t">
                            <td class="px-2 py-1">{{ $row['name'] }}</td>
                            <td class="px-2 py-1">{{ $row['rule'] }}</td>
                            <td class="px-2 py-1">{{ $row['status'] === 'requested' ? 'مطلوبة' : 'مستحقة' }}</td>
                        </tr>
                    @empty
                        <tr><td class="px-2 py-3 text-gray-500" colspan="3">لا توجد مكافآت بانتظار الاعتماد.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    </div>
</x-filament-panels::page>
