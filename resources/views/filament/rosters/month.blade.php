{{-- Every day of the period, a line for each person under their group, in short codes with a colour for each state.
     Needs: $grid (as RosterGrid gives it), $canEdit and $picked. --}}
@php($cells = collect($grid['groups'])->pluck('rows')->flatten(1)->pluck('cells')->flatten(1)->filter())
@php($legend = $cells->unique('short')->sortBy('kind')->values())

<div class="ui-legend">
    @foreach ($legend as $state)
        <span><i class="ui-code kind-{{ $state['kind'] }}">{{ $state['short'] }}</i> {{ $state['label'] }}</span>
    @endforeach
    @if ($cells->contains(fn (array $cell): bool => $cell['cut'] !== null))
        <span><i class="ui-code is-cut" aria-hidden="true"></i> مقطوعة الراحة أو الإجازة</span>
    @endif
</div>

<div class="ui-month" x-data
    x-on:click="const cell = $event.target.closest('[data-entry]'); if (cell) @js($canEdit) ? $wire.clickCell(Number(cell.dataset.entry)) : $wire.openDay(cell.dataset.date)">
    <table>
        <thead>
            <tr>
                <th scope="col">الموظف</th>
                @foreach ($grid['dates'] as $date)
                    @php($day = \Carbon\CarbonImmutable::parse($date))
                    <th scope="col" @class(['is-today' => $day->isToday()])>
                        <button type="button" wire:click="openDay('{{ $date }}')" aria-label="{{ $day->locale('ar')->translatedFormat('l j/n') }}">
                            <span>{{ $day->locale('ar')->minDayName }}</span>
                            <b>{{ $day->format('j') }}</b>
                        </button>
                    </th>
                @endforeach
            </tr>
        </thead>

        @foreach ($grid['groups'] as $group)
            <tbody wire:key="group-{{ $group['name'] }}">
                <tr class="ui-month-group">
                    <th scope="rowgroup">{{ $group['name'] }}</th>
                    @foreach ($group['summary'] as $state)
                        <td>{{ $state['short'] ?? '' }}</td>
                    @endforeach
                </tr>

                @foreach ($group['rows'] as $row)
                    <tr wire:key="row-{{ $group['name'] }}-{{ $row['employee_id'] }}">
                        <th scope="row">{{ $row['name'] }}</th>
                        @foreach ($row['cells'] as $cell)
                            <td>
                                @if ($cell !== null)
                                    @php($label = $cell['label'].($cell['cut'] === null ? '' : '، '.$cell['cut']))
                                    <button type="button" data-entry="{{ $cell['entry_id'] }}" data-date="{{ $cell['date'] }}" title="{{ $label }}"
                                        aria-label="{{ $row['name'] }}، {{ \Carbon\CarbonImmutable::parse($cell['date'])->format('j/n') }}، {{ $label }}"
                                        @if ($picked !== null && $picked['id'] === $cell['entry_id']) aria-pressed="true" @endif
                                        @class(['ui-code', 'kind-'.$cell['kind'], 'is-cover' => $cell['cover'], 'is-cut' => $cell['cut'] !== null])>{{ $cell['short'] }}</button>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        @endforeach
    </table>

    @if ($grid['groups'] === [])
        <p class="ui-empty">لا توجد نوبات في هذا الجدول.</p>
    @endif
</div>
