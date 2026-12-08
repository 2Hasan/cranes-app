<x-filament-panels::page>
    <div class="max-w-md">
        {{ $this->content }}
    </div>
    @include('reports.daily-sheet-body', ['sheet' => $this->sheetData()])
</x-filament-panels::page>
