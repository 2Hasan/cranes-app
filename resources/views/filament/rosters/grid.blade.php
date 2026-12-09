<div class="min-w-0 max-w-full overflow-x-auto">
    <table class="min-w-max border-separate border-spacing-0 text-sm">
        <thead>
            <tr>
                <th class="sticky right-0 z-10 bg-white px-2 py-1 text-right dark:bg-gray-900">الموظف</th>
                @foreach ($dates as $date)
                    <th class="px-1 py-1 text-center font-normal text-gray-500" dir="ltr">{{ \Carbon\CarbonImmutable::parse($date)->format('d') }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="sticky right-0 z-10 whitespace-nowrap bg-white px-2 py-1 font-semibold dark:bg-gray-900">{{ $row['name'] }}</td>
                    @foreach ($row['cells'] as $cell)
                        <td class="whitespace-nowrap border-t px-2 py-2 text-center">{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td class="px-2 py-3 text-gray-500">لا توجد إدخالات في هذا الجدول.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
