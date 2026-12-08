<div class="space-y-4 text-sm">
    @if ($older === null)
        <p class="text-gray-500">لا توجد نسخة سابقة للمقارنة.</p>
    @else
        <p>
            مقارنة النسخة <span dir="ltr">{{ $older->version_no }}</span>
            بالنسخة <span dir="ltr">{{ $newer->version_no }}</span>
        </p>

        @forelse ($changes as $change)
            <div class="rounded-lg border p-3">
                <div class="font-semibold">{{ $names[$change['employee_id']] ?? '' }} — <span dir="ltr">{{ $change['date'] }}</span></div>
                <div>
                    من: {{ $labels[$change['before']] ?? 'لا يوجد إدخال' }}
                    ← إلى: {{ $labels[$change['after']] ?? 'لا يوجد إدخال' }}
                </div>
            </div>
        @empty
            <p class="text-gray-500">لا توجد فروق.</p>
        @endforelse
    @endif
</div>
