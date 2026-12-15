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

        <div class="flex flex-wrap items-center gap-3">
            <div class="inline-flex rounded-lg bg-gray-100 p-1 text-sm dark:bg-gray-800">
                <button type="button" wire:click="$set('gridMode', 'day')"
                    class="rounded-md px-3 py-1.5 font-semibold {{ $gridMode === 'day' ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-900 dark:text-white' : 'text-gray-500' }}">
                    عرض اليوم
                </button>
                <button type="button" wire:click="$set('gridMode', 'matrix')"
                    class="rounded-md px-3 py-1.5 font-semibold {{ $gridMode === 'matrix' ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-900 dark:text-white' : 'text-gray-500' }}">
                    كل الجدول
                </button>
            </div>

            @if ($gridMode === 'day')
                <select wire:model.live="dayDate" class="rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-900">
                    @foreach ($this->days() as $value => $label)
                        <option value="{{ $value }}" @selected($value === $dayDate)>{{ $label }}</option>
                    @endforeach
                </select>
            @endif
        </div>

        @if ($gridMode === 'day')
            @include('filament.rosters.day', ['day' => $this->dayGrid()])
        @else
            @include('filament.rosters.interactive', ['grid' => $this->grid()])
        @endif
    </div>
</x-filament-panels::page>
