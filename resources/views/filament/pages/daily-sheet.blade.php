<x-filament-panels::page>
    <div>
        <div class="ui-stack">
            <div class="ui-toolbar">
                @include('filament.rosters.modes', ['model' => 'mode', 'current' => $mode, 'modes' => ['day' => 'يوم', 'week' => 'أسبوع']])

                <div class="ui-dates">
                    <button type="button" class="ui-step" wire:click="moveDays({{ $mode === 'week' ? -7 : -1 }})" aria-label="السابق">
                        <x-filament::icon icon="heroicon-m-chevron-right" />
                    </button>
                    <label class="ui-date">
                        <span>{{ $this->dayLabel() }}</span>
                        <input type="date" wire:model.live="dayDate" aria-label="اختيار التاريخ" x-on:click="$el.showPicker?.()">
                    </label>
                    <button type="button" class="ui-step" wire:click="moveDays({{ $mode === 'week' ? 7 : 1 }})" aria-label="التالي">
                        <x-filament::icon icon="heroicon-m-chevron-left" />
                    </button>
                    @if ($dayDate !== now()->toDateString())
                        <button type="button" class="ui-target" wire:click="goToday">اليوم</button>
                    @endif
                </div>

                @if (! $editing)
                    <label class="ui-check">
                        <input type="checkbox" wire:model.live="withOff">
                        <span>إظهار من ليست لديه نوبة</span>
                    </label>
                @endif
            </div>

            @if ($editing)
                @php($picked = $this->picked())

                <p class="ui-muted">
                    اضغط على موظف لتبديله أو نقله أو إعطائه إجازة. لا تظهر التعديلات في جدول المشاركة حتى تُعتمد{{ auth()->user()->can('rosters.approve') ? '' : ' ممن له صلاحية الاعتماد' }}.
                </p>

                @foreach ($this->sheets() as $sheet)
                    @include('filament.rosters.board', ['sheet' => $sheet, 'canEdit' => true])
                @endforeach

            @else
                @if ($this->drafts()->isNotEmpty())
                    <div class="ui-note">
                        <p>توجد تعديلات لم تُعتمد على جدول هذه الأيام، ولا تظهر هنا. اضغط «تعديل» لعرضها واعتمادها.</p>
                    </div>
                @endif

                @include('reports.sheet-style')

                <div class="ui-paper">
                    <div id="daily-sheet-printable">
                        @foreach ($this->sheets() as $sheet)
                            @include('reports.daily-sheet-body', ['sheet' => $sheet])
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        @if ($editing)
            @include('filament.rosters.pick-panel')
        @endif
    </div>

    @vite('resources/js/daily-sheet-share.js')
</x-filament-panels::page>
