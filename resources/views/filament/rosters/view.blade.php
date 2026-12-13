<x-filament-panels::page>
    @php($latest = $this->getRecord()->latestVersion())

    <div class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-gray-600 dark:text-gray-400">
                @if ($latest === null)
                    لا توجد نسخة لهذا الجدول بعد.
                @elseif ($latest->isApproved())
                    الجدول معتمد. للتعديل استخدم «تعديل بنسخة جديدة».
                @else
                    اضغط على أي خانة لتعديل النوبة. الضغط على الاسم يقترح بدلاء للتغطية.
                @endif
            </p>

            @if ($latest !== null && ! $latest->isApproved())
                <button type="button" wire:click="toggleSwapMode"
                    class="rounded-lg px-3 py-2 text-sm font-semibold {{ $swapMode ? 'bg-amber-500 text-white' : 'bg-gray-900 text-white dark:bg-white dark:text-gray-900' }}">
                    {{ $swapMode ? 'إلغاء وضع التبديل' : 'تبديل موظف' }}
                </button>
            @endif
        </div>

        @if ($swapMode)
            <div class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-900/30 dark:text-amber-200">
                {{ $swapFirst === null ? 'اضغط على النوبة الأولى.' : 'الآن اضغط على النوبة الثانية للتبديل معها.' }}
            </div>
        @endif

        @include('filament.rosters.interactive', ['grid' => $this->grid()])
    </div>
</x-filament-panels::page>
