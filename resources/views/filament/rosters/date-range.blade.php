{{-- The first and the last date of what is on show, each picked from a calendar. Needs: $dates, the property each one sets
     and its value now as [first, last]. Takes $min and $max, the days that can be picked. --}}
<div class="ui-dates is-range">
    @foreach ($dates as $model => $value)
        @php($label = $loop->first ? 'من' : 'إلى')
        <label class="ui-date">
            <span><span class="ui-muted">{{ $label }}</span> {{ \Carbon\CarbonImmutable::parse($value)->format('j/n/Y') }}</span>
            <input type="date" wire:model.live="{{ $model }}" aria-label="{{ $label }} تاريخ" x-on:click="$el.showPicker?.()" @isset($min) min="{{ $min }}" max="{{ $max }}" @endisset>
        </label>
    @endforeach
</div>
