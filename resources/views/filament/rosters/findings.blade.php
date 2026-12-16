<div class="space-y-6 text-sm">
    <section>
        <h3 class="mb-2 font-semibold">المخالفات</h3>
        @forelse ($findings as $finding)
            <div class="mb-2 rounded-lg border p-3 {{ $finding['severity'] === 'block' ? 'border-red-300' : 'border-amber-300' }}">
                <div class="font-semibold">
                    {{ $finding['employee'] ?? '' }} — {{ $finding['date'] }}
                    <span class="{{ $finding['severity'] === 'block' ? 'text-red-600' : 'text-amber-600' }}">
                        ({{ $finding['severity'] === 'block' ? 'منع' : 'تحذير' }})
                    </span>
                </div>
                <div>{{ $finding['message'] }}</div>
            </div>
        @empty
            <p class="text-gray-500">لا توجد مخالفات.</p>
        @endforelse
    </section>

    <section>
        <h3 class="mb-2 font-semibold">النقص عن الحد الأدنى</h3>
        @forelse ($understaffed as $shortage)
            <div class="mb-2 rounded-lg border border-amber-300 p-3">
                {{ $shortage['date'] }} — {{ isset($shortage['group']) ? $shortage['group'].'، ' : '' }}{{ $shortage['shift'] }}: {{ $shortage['count'] }} من {{ $shortage['minimum'] }}
            </div>
        @empty
            <p class="text-gray-500">لا يوجد نقص.</p>
        @endforelse
    </section>
</div>
