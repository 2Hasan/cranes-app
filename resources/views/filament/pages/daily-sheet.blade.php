<x-filament-panels::page>
    <div>
        <div class="ui-stack">
            <div class="ui-toolbar">
                @if (! $editing && $this->canSeeDuties())
                    @include('filament.rosters.modes', ['model' => 'show', 'current' => $show, 'modes' => ['schedule' => 'الجدول', 'duties' => 'الواجبات'], 'name' => 'ما يُشارك'])
                @endif

                @include('filament.rosters.modes', ['model' => 'mode', 'current' => $mode, 'modes' => ['day' => 'يوم', 'week' => 'أسبوع', 'range' => 'فترة']])

                @if ($mode === 'range')
                    <div wire:key="range">
                        @include('filament.rosters.date-range', ['dates' => ['dayDate' => $dayDate, 'lastDate' => $lastDate]])
                    </div>
                @else
                    <div class="ui-dates" wire:key="day">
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

                    {{-- While editing it is beside the date of each day. --}}
                    @if ($mode === 'day' && ! $editing && $this->canGiveOwedLeave())
                        <button type="button" class="ui-target" wire:click="mountAction('leavePriority', { date: '{{ $dayDate }}' })">مستحقو الإجازة</button>
                    @endif
                @endif

                @if (! $editing && ! $this->showsDuties())
                    <div class="ui-toolbar">
                        <label class="ui-check">
                            <input type="checkbox" wire:model.live="withLeave">
                            <span>إظهار من في إجازة</span>
                        </label>
                        <label class="ui-check">
                            <input type="checkbox" wire:model.live="withOff">
                            <span>إظهار من ليست لديه نوبة</span>
                        </label>
                    </div>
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

                {{-- The pictures on their way, then the button for a phone that only opens its share window on a tap. --}}
                <div
                    wire:ignore
                    wire:key="pictures-{{ $show }}-{{ $this->shareLabel() }}-{{ $withOff ? 'all' : 'shifts' }}-{{ $withLeave ? 'leave' : 'present' }}"
                    class="ui-note"
                    role="status"
                    x-data="{ made: 0, total: 0, files: null }"
                    x-on:sheet-pictures.window="({ made, total, files } = $event.detail)"
                    x-show="total > 1 || files"
                    x-cloak
                >
                    <p x-text="files ? 'الصور جاهزة. كل صورة فيها أيام كاملة لتبقى الكتابة واضحة.' : `جارٍ تجهيز الصور: ${made} من ${total}`"></p>
                    <button type="button" class="ui-target is-main" x-show="files" x-on:click="window.sharePictures(files)">مشاركة الصور</button>
                </div>

                @if ($this->showsDuties())
                    @include('reports.duty-style')

                    <div class="ui-paper is-wide" wire:key="duties">
                        <div id="daily-sheet-printable" data-width="1100">
                            @foreach ($this->duties() as $sheet)
                                @include('reports.duty-sheet', ['sheet' => $sheet, 'withFooter' => true])
                            @endforeach
                        </div>
                    </div>
                @else
                    @include('reports.sheet-style')

                    <div class="ui-paper" wire:key="schedule">
                        <div id="daily-sheet-printable">
                            @foreach ($this->sheets() as $sheet)
                                @include('reports.daily-sheet-body', ['sheet' => $sheet])
                            @endforeach
                        </div>
                    </div>
                @endif
            @endif
        </div>

        @if ($editing)
            @include('filament.rosters.pick-panel')
        @endif
    </div>

    @vite('resources/js/daily-sheet-share.js')
</x-filament-panels::page>
