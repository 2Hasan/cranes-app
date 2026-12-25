<x-filament-panels::page>
    @php($status = $this->status())
    @php($canEdit = $this->canEditNow())
    @php($picked = $this->picked())
    @php($canNote = ! $canEdit && $this->canWriteNotes())

    <div>
        <div class="ui-stack">
            <div class="ui-lead">
                <span class="ui-status" data-status="{{ $status }}">{{ \App\Services\RosterPeriod::statusLabel($status) }}</span>
                <p>{{ $this->hint() }}</p>
            </div>

            @if ($status !== 'none' && auth()->user()->can('rosters.manage'))
                @include('filament.rosters.missing', ['missing' => $this->missing()])
            @endif

            <div class="ui-toolbar">
                @include('filament.rosters.modes', ['model' => 'gridMode', 'current' => $gridMode, 'modes' => ['day' => 'اليوم', 'week' => 'الأسبوع', 'month' => 'كل الأيام']])

                @if ($gridMode !== 'month')
                    @include('filament.rosters.date-strip', ['dates' => $this->dates(), 'selected' => $this->selectedDay(), 'span' => $gridMode === 'week' ? 7 : 1])
                @endif
            </div>

            @if ($gridMode === 'month')
                @include('filament.rosters.month', ['grid' => $this->grid()])
            @else
                @foreach ($this->sheets() as $sheet)
                    @include('filament.rosters.board', ['sheet' => $sheet])
                @endforeach
            @endif
        </div>

        @include('filament.rosters.pick-panel')
    </div>
</x-filament-panels::page>
