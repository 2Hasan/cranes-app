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
        #daily-sheet-printable { background: #ffffff; color: #14202b; padding: 16px; max-width: 640px; font-size: 14px; overflow-x: auto; }
        #daily-sheet-printable .top { border: 1px solid #cdd5db; border-bottom: 3px solid #f2b705; padding: 6px 10px; margin-bottom: 8px; color: #16324a; font-size: 13px; }
        #daily-sheet-printable .top span { margin-left: 14px; }
        #daily-sheet-printable table.grid { width: 100%; border-collapse: collapse; min-width: 480px; }
        #daily-sheet-printable table.grid th, #daily-sheet-printable table.grid td { border: 1px solid #cdd5db; padding: 5px 6px; text-align: right; }
        #daily-sheet-printable table.grid th.shift-name { background: #f3f5f7; font-weight: bold; color: #16324a; }
        #daily-sheet-printable table.grid th.code { background: #f3f5f7; font-weight: bold; color: #b07d00; text-align: center; width: 14%; }
        #daily-sheet-printable table.grid td.name { font-weight: bold; }
        #daily-sheet-printable table.grid td.code { color: #c62828; font-weight: bold; text-align: center; width: 14%; }
        #daily-sheet-printable table.grid td.leave { background: #fff7e0; }
        #daily-sheet-printable .tag { font-size: 11px; color: #ffffff; background: #16324a; padding: 0 4px; margin-right: 4px; border-radius: 4px; }
        #daily-sheet-printable .covers { margin-top: 10px; border: 1px solid #cdd5db; padding: 6px 8px; }
        #daily-sheet-printable .covers-title { font-weight: bold; color: #16324a; margin-bottom: 4px; }
        #daily-sheet-printable .cover-row { padding: 3px 0; border-bottom: 1px dotted #cdd5db; }
        #daily-sheet-printable .meta { color: #566774; font-size: 12px; }
        #daily-sheet-printable .muted { color: #566774; }
    </style>

    <div id="daily-sheet-printable">
        @include('reports.daily-sheet-body', ['sheet' => $sheet])
    </div>

    @vite('resources/js/daily-sheet-share.js')
</x-filament-panels::page>

