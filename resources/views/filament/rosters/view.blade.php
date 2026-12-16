<x-filament-panels::page>
    @php($latest = $this->getRecord()->latestVersion())
    @php($week = $gridMode === 'week' ? $this->weekGrid() : null)

    <div class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-gray-600 dark:text-gray-400">
                @if ($latest === null)
                    لا توجد نسخة لهذا الجدول بعد.
                @elseif ($latest->isApproved())
                    الجدول معتمد. للتعديل استخدم «تعديل بنسخة جديدة».
                @else
                    اضغط على شخص لاختياره، ثم على شخص آخر لتبديل نوبتيهما، أو على «انقل هنا» لنقله لخانة فاضية. التعديل يتم فوراً ويمكن التراجع عنه.
                @endif
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <div class="inline-flex rounded-lg bg-gray-100 p-1 text-sm dark:bg-gray-800">
                <button type="button" wire:click="$set('gridMode', 'day')"
                    class="rounded-md px-3 py-1.5 font-semibold {{ $gridMode === 'day' ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-900 dark:text-white' : 'text-gray-500' }}">
                    عرض اليوم
                </button>
                <button type="button" wire:click="$set('gridMode', 'week')"
                    class="rounded-md px-3 py-1.5 font-semibold {{ $gridMode === 'week' ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-900 dark:text-white' : 'text-gray-500' }}">
                    عرض الأسبوع
                </button>
                <button type="button" wire:click="$set('gridMode', 'matrix')"
                    class="rounded-md px-3 py-1.5 font-semibold {{ $gridMode === 'matrix' ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-900 dark:text-white' : 'text-gray-500' }}">
                    كل الجدول
                </button>
            </div>

            @if ($this->hasOtherGroups())
                <div class="inline-flex rounded-lg bg-gray-100 p-1 text-sm dark:bg-gray-800">
                    <button type="button" wire:click="$set('allGroups', true)"
                        class="rounded-md px-3 py-1.5 font-semibold {{ $allGroups ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-900 dark:text-white' : 'text-gray-500' }}">
                        كل المجموعات
                    </button>
                    <button type="button" wire:click="$set('allGroups', false)"
                        class="rounded-md px-3 py-1.5 font-semibold {{ $allGroups ? 'text-gray-500' : 'bg-white text-gray-900 shadow-sm dark:bg-gray-900 dark:text-white' }}">
                        {{ $this->getRecord()->group->name }} فقط
                    </button>
                </div>
            @endif

            @if ($gridMode !== 'matrix')
                <select wire:model.live="dayDate" class="rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-900">
                    @foreach ($this->days() as $value => $label)
                        <option value="{{ $value }}" @selected($value === $dayDate)>{{ $label }}</option>
                    @endforeach
                </select>
            @endif

            @if ($week !== null)
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <button type="button" wire:click="moveWeek(-7)" class="rounded-lg bg-gray-100 px-3 py-2 font-semibold dark:bg-gray-800">الأسبوع السابق</button>
                    <span class="font-semibold">{{ \Carbon\CarbonImmutable::parse($week['from'])->format('j/n') }} – {{ \Carbon\CarbonImmutable::parse($week['to'])->format('j/n/Y') }}</span>
                    <button type="button" wire:click="moveWeek(7)" class="rounded-lg bg-gray-100 px-3 py-2 font-semibold dark:bg-gray-800">الأسبوع التالي</button>
                </div>
            @endif
        </div>

        @if ($gridMode === 'day')
            @include('filament.rosters.day', ['day' => $this->dayGrid()])
        @elseif ($gridMode === 'week')
            @include('filament.rosters.week', ['week' => $week])
        @else
            @include('filament.rosters.interactive', ['grid' => $this->grid()])
        @endif
    </div>

    @include('filament.rosters.swap-bar', ['shiftMenu' => true])
</x-filament-panels::page>
