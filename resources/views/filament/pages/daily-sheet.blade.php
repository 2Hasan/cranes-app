<x-filament-panels::page>
    <div class="max-w-md">
        {{ $this->content }}
    </div>
    @php($sheet = $this->sheetData())

    <div class="mt-4 flex flex-wrap gap-2">
        <button type="button" data-sheet-png="#daily-sheet-printable" data-date="{{ $sheet['date'] }}"
            class="rounded-lg bg-gray-900 px-4 py-2 text-sm text-white dark:bg-white dark:text-gray-900">
            تصدير PNG ومشاركته
        </button>
    </div>

    @include('reports.sheet-style')

    <style>
        #daily-sheet-printable { background: #ffffff; color: #000000; padding: 16px; font-family: Arial, Tahoma, sans-serif; overflow-x: auto; }
        #daily-sheet-printable .sheet-table { min-width: 620px; }
    </style>

    <div id="daily-sheet-printable">
        @include('reports.daily-sheet-body', ['sheet' => $sheet])
    </div>

    @vite('resources/js/daily-sheet-share.js')
</x-filament-panels::page>
