@php($shownDay = \Carbon\CarbonImmutable::parse($day['date']))

<div class="space-y-2">
    <div class="flex flex-wrap items-center gap-x-6 gap-y-1 rounded-lg bg-gray-50 px-3 py-2 text-sm dark:bg-white/5">
        <span>اليوم: <strong>{{ $shownDay->locale('ar')->translatedFormat('l') }}</strong></span>
        <span>التاريخ: <strong dir="ltr">{{ $shownDay->format('d/m/Y') }}</strong></span>
        @if ($day['group'] !== '')
            <span>المجموعة: <strong>{{ $day['group'] }}</strong></span>
        @endif
    </div>

    <div class="min-w-0 max-w-full overflow-x-auto rounded-xl bg-white p-2 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        <table class="min-w-max border-separate border-spacing-1 text-sm">
            <thead>
                <tr>
                    @foreach ($day['shifts'] as $shiftName)
                        <th colspan="2" class="px-2 py-1 text-center font-semibold">{{ $shiftName }}</th>
                    @endforeach
                </tr>
                <tr>
                    @foreach ($day['shifts'] as $shiftName)
                        <th class="px-2 py-1 text-right text-xs font-normal text-gray-500">الاسم</th>
                        <th class="px-2 py-1 text-center text-xs font-bold text-red-600">{{ $day['group'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($day['lines'] as $line)
                    <tr>
                        @foreach ($line as $cell)
                            @if ($cell === null)
                                <td></td>
                                <td></td>
                            @else
                                <td class="whitespace-nowrap">
                                    <button type="button" wire:click="suggestFor({{ $cell['employee_id'] }})" class="font-semibold hover:underline">{{ $cell['name'] }}</button>
                                    @if ($cell['cover'])
                                        <span class="rounded bg-teal-100 px-1 text-[11px] text-teal-900">تغطية</span>
                                    @endif
                                </td>
                                <td>
                                    <button type="button" wire:click="clickCell({{ $cell['entry_id'] }})"
                                        class="min-w-14 whitespace-nowrap rounded-md px-2 py-1 text-xs font-bold {{ $swapFirst === $cell['entry_id'] ? 'ring-2 ring-amber-500' : '' }} {{ $cell['status'] === 'leave' ? 'bg-amber-100 text-amber-900' : ($cell['status'] === 'absent' ? 'bg-red-100 text-red-900' : 'text-red-600') }}">
                                        {{ $cell['code'] }}
                                    </button>
                                </td>
                            @endif
                        @endforeach
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ max(2, 2 * count($day['shifts'])) }}" class="px-2 py-3 text-gray-500">لا يوجد أحد على هذا اليوم.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
