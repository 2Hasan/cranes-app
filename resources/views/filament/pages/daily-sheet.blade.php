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

    <style>
        #daily-sheet-printable { background: #ffffff; color: #14202b; padding: 16px; max-width: 480px; font-size: 14px; }
        #daily-sheet-printable .head { border-bottom: 3px solid #f2b705; padding-bottom: 6px; margin-bottom: 10px; }
        #daily-sheet-printable .day { font-size: 20px; font-weight: bold; color: #16324a; }
        #daily-sheet-printable .date, #daily-sheet-printable .sup { color: #566774; font-size: 12px; }
        #daily-sheet-printable .shift { margin-bottom: 10px; border: 1px solid #cdd5db; padding: 6px 8px; }
        #daily-sheet-printable .shift-title { font-weight: bold; font-size: 15px; margin-bottom: 4px; color: #16324a; }
        #daily-sheet-printable .shift-group { font-weight: bold; font-size: 13px; margin-bottom: 2px; color: #b07d00; }
        #daily-sheet-printable .row { padding: 3px 0; border-bottom: 1px dotted #cdd5db; }
        #daily-sheet-printable .name { font-weight: bold; margin-left: 8px; }
        #daily-sheet-printable .meta { color: #566774; font-size: 12px; }
        #daily-sheet-printable .muted { color: #566774; }
    </style>

    <div id="daily-sheet-printable">
        @include('reports.daily-sheet-body', ['sheet' => $sheet])
    </div>

    @vite('resources/js/daily-sheet-share.js')
</x-filament-panels::page>

