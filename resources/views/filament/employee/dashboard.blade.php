<x-filament-panels::page>
    @php($summary = $this->portalSummary())
    <div class="space-y-6 text-sm">
        <section>
            <h2 class="mb-2 font-semibold">الرقم الوظيفي: <span dir="ltr">{{ auth()->user()->employee->employee_number }}</span></h2>
        </section>

        <section>
            <h3 class="mb-2 font-semibold">النوبات القادمة (14 يوماً)</h3>
            @forelse ($summary['upcoming'] as $entry)
                <div class="mb-2 rounded-lg border p-3">
                    <span dir="ltr">{{ $entry->work_date->format('Y-m-d') }}</span>
                    —
                    @if ($entry->shift_type_id)
                        {{ $entry->shiftType->name }}
                        <span class="text-gray-500">({{ substr((string) $entry->starts_at, 11, 5) }} - {{ substr((string) $entry->ends_at, 11, 5) }})</span>
                    @else
                        {{ $entry->off_label ?? 'راحة' }}
                    @endif
                    @if ($entry->status === 'leave')
                        <span class="font-semibold">— إجازة</span>
                    @elseif ($entry->status === 'cover')
                        <span class="font-semibold">— تغطية</span>
                    @endif
                </div>
            @empty
                <p class="text-gray-500">لا توجد نوبات مجدولة في الأيام القادمة.</p>
            @endforelse
        </section>

        <section>
            <h3 class="mb-2 font-semibold">الأرصدة</h3>
            @forelse ($summary['balances'] as $name => $days)
                <div class="mb-1">{{ $name }}: <span dir="ltr">{{ $days }}</span> يوم</div>
            @empty
                <p class="text-gray-500">لا توجد أرصدة إجازات.</p>
            @endforelse
        </section>

        <section>
            <h3 class="mb-2 font-semibold">طلبات الإجازة</h3>
            @forelse ($summary['leaves'] as $leave)
                <div class="mb-2 rounded-lg border p-3">
                    {{ $leave->leaveType->name }} —
                    <span dir="ltr">{{ $leave->starts_on->format('Y-m-d') }} → {{ $leave->ends_on->format('Y-m-d') }}</span>
                    — الحالة: {{ $leave->status }}
                </div>
            @empty
                <p class="text-gray-500">لا توجد طلبات.</p>
            @endforelse
        </section>

        <section>
            <h3 class="mb-2 font-semibold">النقاط والمكافآت</h3>
            <div>الرصيد: <span dir="ltr">{{ $summary['points']['balance'] }}</span> نقطة — المكتسبة: <span dir="ltr">{{ $summary['points']['earned'] }}</span> — المستبدلة: <span dir="ltr">{{ $summary['points']['redeemed'] }}</span></div>
            @forelse ($summary['claims'] as $claim)
                <div class="mt-2 rounded-lg border p-3">
                    {{ $claim->rule->name }} — الحالة: {{ $claim->status }}
                </div>
            @empty
                <p class="mt-2 text-gray-500">لا توجد مكافآت.</p>
            @endforelse
        </section>
    </div>
</x-filament-panels::page>
