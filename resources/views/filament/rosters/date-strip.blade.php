{{-- The days of the roster in one row to pick from, with the chosen one kept in sight. Needs: $dates (Y-m-d),
     $selected (a date) and $span (how many days are shown from it). --}}
@php($lastShown = $selected->addDays($span - 1)->toDateString())

<div class="ui-days">
    <button type="button" class="ui-step" wire:click="moveDays({{ -$span }})" @disabled($selected->toDateString() === $dates[0]) aria-label="السابق">
        <x-filament::icon icon="heroicon-m-chevron-right" />
    </button>

    <div class="ui-strip" x-data
        x-effect="$wire.dayDate; $nextTick(() => { const day = $el.querySelector('[aria-current]'); if (day) $el.scrollTo({ left: day.offsetLeft - ($el.clientWidth - day.offsetWidth) / 2 }) })">
        @foreach ($dates as $date)
            @php($day = \Carbon\CarbonImmutable::parse($date))
            <button type="button" wire:key="day-{{ $date }}" wire:click="goTo('{{ $date }}')"
                @if ($date === $selected->toDateString()) aria-current="date" @endif
                @class(['ui-day', 'is-shown' => $date >= $selected->toDateString() && $date <= $lastShown, 'is-today' => $day->isToday()])>
                <span>{{ $day->locale('ar')->translatedFormat('l') }}</span>
                <b>{{ $day->format('j/n') }}</b>
            </button>
        @endforeach
    </div>

    <button type="button" class="ui-step" wire:click="moveDays({{ $span }})" @disabled($lastShown >= end($dates)) aria-label="التالي">
        <x-filament::icon icon="heroicon-m-chevron-left" />
    </button>
</div>
