<x-filament-panels::page>
    <div class="max-w-3xl">
        {{ $this->content }}
    </div>

    @php($month = $this->monthView())

    <div class="hidden grid-cols-7 gap-px overflow-x-auto rounded-xl bg-gray-200 text-sm ring-1 ring-gray-950/5 md:grid dark:bg-gray-700">
        @foreach ($this->weekdayLabels() as $label)
            <div class="bg-gray-50 p-2 text-center font-semibold dark:bg-gray-800">{{ $label }}</div>
        @endforeach

        @foreach ($month['days'] as $day)
            <div class="min-h-24 bg-white p-2 dark:bg-gray-900 {{ $day['inMonth'] ? '' : 'opacity-40' }} {{ $day['overLimit'] ? 'ring-2 ring-inset ring-red-500' : '' }}">
                <div class="flex items-center justify-between">
                    <span class="flex items-center gap-1">
                        <span class="font-semibold" dir="ltr">{{ \Carbon\CarbonImmutable::parse($day['date'])->day }}</span>
                        @if ($day['overLimit'])
                            <span class="rounded bg-red-600 px-1.5 py-0.5 text-[11px] font-semibold text-white">تحذير</span>
                        @endif
                    </span>
                    @if ($month['limit'] !== null)
                        <span class="text-xs text-gray-500" dir="ltr">{{ $day['count'] }}/{{ $month['limit'] }}</span>
                    @endif
                </div>
                <ul class="mt-1 space-y-0.5 text-xs">
                    @foreach ($day['people'] as $person)
                        <li>{{ $person }}</li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </div>

    {{-- Phones get a day-by-day list: seven narrow columns cannot show names legibly. --}}
    <div class="space-y-2 md:hidden">
        @forelse (collect($month['days'])->filter(fn (array $day): bool => $day['inMonth'] && $day['count'] > 0) as $day)
            <div class="rounded-xl bg-white p-3 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10 {{ $day['overLimit'] ? 'ring-2 ring-inset ring-red-500' : '' }}">
                <div class="flex items-center justify-between">
                    <span class="flex items-center gap-2">
                        <span class="font-semibold" dir="ltr">{{ \Carbon\CarbonImmutable::parse($day['date'])->format('Y-m-d') }}</span>
                        @if ($day['overLimit'])
                            <span class="rounded bg-red-600 px-1.5 py-0.5 text-[11px] font-semibold text-white">تحذير</span>
                        @endif
                    </span>
                    @if ($month['limit'] !== null)
                        <span class="text-xs text-gray-500" dir="ltr">{{ $day['count'] }}/{{ $month['limit'] }}</span>
                    @endif
                </div>
                <ul class="mt-1 space-y-0.5 text-sm">
                    @foreach ($day['people'] as $person)
                        <li>{{ $person }}</li>
                    @endforeach
                </ul>
            </div>
        @empty
            <p class="rounded-xl bg-white p-4 text-center text-sm text-gray-500 ring-1 ring-gray-950/5 dark:bg-gray-900">لا توجد إجازات في هذا الشهر.</p>
        @endforelse
    </div>

    <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        <h3 class="mb-3 font-semibold">الإجازات في الأشهر</h3>
        <table class="min-w-full text-sm">
            <thead><tr><th class="px-2 py-1 text-right">الشهر</th><th class="px-2 py-1 text-right">عدد طلبات الإجازة المعتمدة</th></tr></thead>
            <tbody>
                @foreach ($this->yearView() as $row)
                    <tr class="border-t">
                        <td class="px-2 py-1">{{ \Carbon\CarbonImmutable::createFromFormat('Y-m', $row['month'])->translatedFormat('F Y') }}</td>
                        <td class="px-2 py-1" dir="ltr">{{ $row['requests'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
</x-filament-panels::page>
