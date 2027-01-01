{{-- One day of the roster, laid out as the printed sheet: a column for each shift with names and call signs, those on
     leave under a blank line, and those with no shift below. On a phone the columns go one under the other. A person is
     tapped to pick them, and a picked one is moved with «نقل إلى هنا». When the roster is not open for changes, those
     tapped are picked for a note.
     Needs: $sheet (a day of DailySheet), $canEdit and $picked (as picked() gives it, or null). Takes $canNote, and
     $swapsSign when the next tap swaps call signs, so there is nowhere to move to. --}}
@php($canNote = $canNote ?? false)
@php($onThisDay = $picked !== null && ! ($swapsSign ?? false) && $picked['date'] === $sheet['date'])

<section class="ui-board" wire:key="board-{{ $sheet['date'] }}"
    @if ($canEdit || $canNote) x-data x-on:click="const cell = $event.target.closest('[data-entry]'); if (cell) $wire.{{ $canEdit ? 'clickCell' : 'pickForNote' }}(Number(cell.dataset.entry))" @endif>
    <header class="ui-board-day">
        <b>{{ $sheet['weekday'] }}</b>
        <span>{{ $sheet['date_label'] }}</span>
        @if ($sheet['has_roster'] && $this->canGiveOwedLeave())
            <button type="button" wire:click="mountAction('leavePriority', { date: '{{ $sheet['date'] }}' })">مستحقو الإجازة</button>
        @endif
    </header>

    @if (! $sheet['has_roster'])
        <p class="ui-empty">لا يوجد جدول لهذا اليوم.</p>
    @else
        <div class="ui-board-shifts" style="--lines: {{ count($sheet['lines']) + 1 }}">
            @foreach ($sheet['shifts'] as $column => $shift)
                @php($people = array_column($sheet['lines'], $column))
                @php($blank = array_search(null, $people, true))
                @php($isTarget = $onThisDay && ! in_array($picked['id'], array_column($shift['people'], 'entry_id'), true))

                <div class="ui-column kind-{{ $shift['code'] }}" wire:key="shift-{{ $sheet['date'] }}-{{ $shift['id'] }}">
                    <div class="ui-column-head">
                        <span class="ui-column-name">نوبة {{ $shift['name'] }}</span>
                        <span class="ui-column-hours" dir="ltr">{{ $shift['hours'] }}</span>
                    </div>

                    @foreach ($people as $line => $cell)
                        @if ($cell !== null)
                            @include('filament.rosters.person', ['cell' => $cell, 'withGroup' => true])
                        @elseif ($line === $blank && $isTarget)
                            <button type="button" class="ui-person ui-drop" wire:click="moveHere(@js($sheet['date']), @js($shift['id']))">نقل إلى هنا</button>
                        @else
                            <div class="ui-person ui-filler" aria-hidden="true"></div>
                        @endif
                    @endforeach
                </div>
            @endforeach
        </div>

        <div class="ui-off">
            <h3>خارج النوبات</h3>

            {{-- The picked one is offered each reason once: in the box of their own group, or in the first one. --}}
            @php($dropBoxes = $onThisDay ? collect($sheet['off'])->sortByDesc(fn (array $off): bool => $off['groups'] === $picked['group'])->unique('label')->keys()->all() : [])

            @foreach ($sheet['off'] as $box => $off)
                <div class="ui-off-group" wire:key="off-{{ $sheet['date'] }}-{{ $off['label'] }}-{{ $off['groups'] }}">
                    <div class="ui-off-head">
                        <span>{{ $off['label'] }}</span>
                        <span class="ui-column-group">{{ $off['groups'] }}</span>
                        <span class="ui-count">{{ count($off['people']) }}</span>
                    </div>

                    <div class="ui-off-people">
                        @foreach ($off['people'] as $cell)
                            @include('filament.rosters.person', ['cell' => $cell])
                        @endforeach

                        @if (in_array($box, $dropBoxes, true) && ! in_array($picked['id'], array_column($off['people'], 'entry_id'), true))
                            <button type="button" class="ui-person ui-drop" wire:click="moveHere(@js($sheet['date']), null, @js($off['label']))">نقل إلى هنا</button>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</section>
