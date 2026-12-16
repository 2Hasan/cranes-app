<div class="min-w-0 max-w-full overflow-x-auto rounded-xl bg-white p-2 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
    <table class="min-w-max border-separate border-spacing-1 text-sm">
        <thead>
            <tr>
                <th class="sticky right-0 z-10 bg-white px-2 py-1 text-right dark:bg-gray-900">الموظف</th>
                @foreach ($grid['dates'] as $date)
                    <th class="px-1 py-1 text-center text-xs font-normal text-gray-500">
                        <span class="block">{{ \Carbon\CarbonImmutable::parse($date)->locale('ar')->translatedFormat('l') }}</span>
                        <span class="block" dir="ltr">{{ \Carbon\CarbonImmutable::parse($date)->format('j/n') }}</span>
                    </th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @php($shownGroup = null)
            @forelse ($grid['rows'] as $row)
                @if ($row['group'] !== $shownGroup)
                    @php($shownGroup = $row['group'])
                    <tr class="font-bold">
                        <td class="sticky right-0 z-10 whitespace-nowrap rounded-md bg-gray-200 px-2 py-1 dark:bg-gray-800">{{ $grid['groupNames'][$shownGroup] }}</td>
                        @foreach ($grid['summaries'][$shownGroup] as $summary)
                            <td class="whitespace-nowrap rounded-md bg-gray-200 px-2 py-1 text-center text-xs dark:bg-gray-800">{{ $summary }}</td>
                        @endforeach
                    </tr>
                @endif
                <tr>
                    <td class="sticky right-0 z-10 whitespace-nowrap bg-white px-2 py-1 dark:bg-gray-900">
                        <button type="button" wire:click="suggestFor({{ $row['employee_id'] }})" class="font-semibold hover:underline">{{ $row['name'] }}</button>
                    </td>
                    @foreach ($row['cells'] as $cell)
                        @if ($cell === null)
                            <td></td>
                        @else
                            <td>
                                <button type="button" wire:click="clickCell({{ $cell['entry_id'] }})"
                                    class="min-w-16 whitespace-nowrap rounded-md px-2 py-1 text-xs {{ $swapFirst === $cell['entry_id'] ? 'ring-2 ring-amber-500' : '' }} {{ $cell['status'] === 'leave' ? 'bg-amber-100 text-amber-900' : ($cell['status'] === 'absent' ? 'bg-red-100 text-red-900' : ($cell['working'] ? 'bg-teal-50 text-teal-900' : 'bg-gray-100 text-gray-600')) }}">
                                    {{ $cell['label'] !== '' ? $cell['label'] : 'راحة' }}
                                </button>
                            </td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td class="px-2 py-3 text-gray-500">لا توجد إدخالات في هذا الجدول.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
