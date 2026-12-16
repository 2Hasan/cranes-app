<x-filament-panels::page>
    <div class="max-w-md">
        {{ $this->content }}
    </div>

    <div class="mt-4 flex flex-wrap items-center gap-2">
        <div class="inline-flex rounded-lg bg-gray-100 p-1 text-sm dark:bg-gray-800">
            <button type="button" wire:click="$set('mode', 'day')"
                class="rounded-md px-3 py-1.5 font-semibold {{ $mode === 'day' ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-900 dark:text-white' : 'text-gray-500' }}">
                يوم
            </button>
            <button type="button" wire:click="$set('mode', 'week')"
                class="rounded-md px-3 py-1.5 font-semibold {{ $mode === 'week' ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-900 dark:text-white' : 'text-gray-500' }}">
                أسبوع
            </button>
        </div>

        @if ($mode === 'week')
            <button type="button" wire:click="moveWeek(-7)" class="rounded-lg bg-gray-100 px-3 py-2 text-sm font-semibold dark:bg-gray-800">الأسبوع السابق</button>
            <span class="text-sm font-semibold">{{ $this->weekLabel() }}</span>
            <button type="button" wire:click="moveWeek(7)" class="rounded-lg bg-gray-100 px-3 py-2 text-sm font-semibold dark:bg-gray-800">الأسبوع التالي</button>
        @endif
    </div>

    @if ($editing)
        <p class="text-sm text-gray-600 dark:text-gray-400">
            اضغط على شخص ثم على شخص آخر لتبديل نوبتيهما، أو على «انقل هنا» لنقله لخانة فاضية. التعديل لا يظهر في جدول المشاركة إلا بعد {{ $this::canPublish() ? '«نشر التعديلات»' : 'أن ينشره من له صلاحية الاعتماد' }}.
        </p>

        <div class="space-y-4">
            @foreach ($this->sheets() as $sheet)
                @include('filament.rosters.editable-sheet', [
                    'weekday' => $sheet['weekday'],
                    'dateLabel' => \Carbon\CarbonImmutable::parse($sheet['date'])->format('j/n/Y'),
                    'date' => $sheet['date'],
                    'headers' => $sheet['shifts'],
                    'lines' => $sheet['grid'],
                    'away' => $sheet['away'],
                ])
            @endforeach
        </div>

        @include('filament.rosters.swap-bar', ['shiftMenu' => false])
    @else
        @if ($this->drafts()->isNotEmpty())
            <p class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-900 dark:text-amber-100">
                لهذه الأيام مسودة لم تُنشر، فلا تظهر هنا. اضغط «تعديل» لعرضها.
            </p>
        @endif

        <div class="flex flex-wrap gap-2">
            <button type="button" data-sheet-png="#daily-sheet-printable" data-date="{{ $this->shareLabel() }}"
                class="rounded-lg bg-gray-900 px-4 py-2 text-sm text-white dark:bg-white dark:text-gray-900">
                تصدير PNG ومشاركته
            </button>
        </div>

        @include('reports.sheet-style')

        <style>
            #daily-sheet-printable { background: #ffffff; color: #000000; padding: 16px; font-family: Arial, Tahoma, sans-serif; overflow-x: auto; }
            #daily-sheet-printable .sheet-table { min-width: 620px; }
        </style>

        <div id="daily-sheet-printable" class="space-y-4">
            @foreach ($this->sheets() as $sheet)
                @include('reports.daily-sheet-body', ['sheet' => $sheet])
            @endforeach
        </div>
    @endif

    @vite('resources/js/daily-sheet-share.js')
</x-filament-panels::page>
