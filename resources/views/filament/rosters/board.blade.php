{{-- One day of the roster, laid out as the printed sheet: a column for each shift with names and call signs, those on
     leave under a blank line, and those with no shift below. On a phone the columns go one under the other. A person is
     tapped to pick them, and a picked one is moved with «نقل إلى هنا».
     Needs: $sheet (a day of DailySheet), $canEdit and $picked (as picked() gives it, or null). --}}
@php($onThisDay = $picked !== null && $picked['date'] === $sheet['date'])

<section class="ui-board" wire:key="board-{{ $sheet['date'] }}"
    @if ($canEdit) x-data x-on:click="const cell = $event.target.closest('[data-entry]'); if (cell) $wire.clickCell(Number(cell.dataset.entry))" @endif>
    <header class="ui-board-day">
        <b>{{ $sheet['weekday'] }}</b>
        <span>{{ $sheet['date_label'] }}</span>
    </header>

    @if (! $sheet['has_roster'])
        <p class="ui-empty">لا يوجد جدول لهذا اليوم.</p>
    @else
        <div class="ui-board-shifts">
            @foreach ($sheet['shifts'] as $column => $shift)
                @php($people = array_column($sheet['lines'], $column))
                @php($blank = array_search(null, $people, true))
                @php($isTarget = $onThisDay && ! in_array($picked['id'], array_column($shift['people'], 'entry_id'), true))

                <div class="ui-column kind-{{ $shift['code'] }}" wire:key="shift-{{ $sheet['date'] }}-{{ $shift['id'] }}">
                    <div class="ui-column-head">
                        <span class="ui-column-name">نوبة {{ $shift['name'] }}</span>
                        <span class="ui-column-hours" dir="ltr">{{ $shift['hours'] }}</span>
                        <span class="ui-column-group">{{ $shift['groups'] }}</span>
                    </div>

                    @foreach ($people as $line => $cell)
                        @if ($cell !== null)
                            @include('filament.rosters.person', ['cell' => $cell])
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

            @foreach ($sheet['off'] as $off)
                <div class="ui-off-group" wire:key="off-{{ $sheet['date'] }}-{{ $off['label'] }}">
                    <div class="ui-off-head">
                        <span>{{ $off['title'] }}</span>
                        <span class="ui-column-group">{{ $off['groups'] }}</span>
                        <span class="ui-count">{{ count($off['people']) }}</span>
                    </div>

                    <div class="ui-off-people">
                        @foreach ($off['people'] as $cell)
                            @include('filament.rosters.person', ['cell' => $cell])
                        @endforeach

                        @if ($onThisDay && ! in_array($picked['id'], array_column($off['people'], 'entry_id'), true))
                            <button type="button" class="ui-person ui-drop" wire:click="moveHere(@js($sheet['date']), null, @js($off['label']))">نقل إلى هنا</button>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</section>
