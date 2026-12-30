{{-- The day as a band of its shifts, each at its own hours, with a marker at the time now. Extra shifts run at the same
     time as the day's own, so they are on a line under them. The marker moves by itself while the page is open. Needs:
     $today (as HomeFigures::today() gives it). --}}
@php($length = max(1, $today['minutes']))

<div class="ui-band"
    x-data="{ began: {{ $today['began']->getTimestamp() }}, elapsed: {{ $today['elapsed'] }}, tick() { this.elapsed = Math.floor((Date.now() / 1000 - this.began) / 60) } }"
    x-init="setInterval(() => tick(), 30000)">
    @foreach (collect($today['shifts'])->groupBy('lane')->sortKeys() as $lane)
        <div class="ui-band-lane">
            @foreach ($lane as $shift)
                <div class="ui-band-shift kind-{{ $shift['code'] }}" style="margin-inline-start: {{ $shift['from'] / $length * 100 }}%; width: {{ $shift['minutes'] / $length * 100 }}%">
                    <b>{{ $shift['name'] }}</b>
                    <span dir="ltr">{{ $shift['hours'] }}</span>
                    @if ($today['has_roster'])
                        <span>{{ $shift['groups'] === '' ? '' : 'المجموعة '.$shift['groups'].'،' }} {{ $shift['people'] }} <span class="ui-band-word">على النوبة</span></span>
                    @endif
                </div>
            @endforeach
        </div>
    @endforeach

    <div class="ui-band-now" style="inset-inline-start: {{ min(100, $today['elapsed'] / $length * 100) }}%"
        x-bind:style="{ insetInlineStart: Math.min(100, elapsed / {{ $length }} * 100) + '%' }">
        <span x-text="new Date((began + elapsed * 60) * 1000).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: @js(config('app.timezone')) })">{{ now()->format('H:i') }}</span>
    </div>
</div>

@if (! $today['has_roster'])
    <p class="ui-empty">لا يوجد جدول معتمد لهذا اليوم.</p>
@endif
