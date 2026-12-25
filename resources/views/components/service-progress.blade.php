@php
    $schedule = app(\App\Services\ServiceSchedule::class);
    $state = $schedule->for($record);
    $progress = max($state['date_progress'] ?? 0, $state['km_progress'] ?? 0);
    $width = $state['state'] === \App\Services\ServiceSchedule::STATE_LATE ? 100 : (int) round($progress * 100);
@endphp

<div class="ui-service" data-state="{{ $state['state'] }}">
    <p>{{ $schedule->summary($state) }}</p>

    @if ($state['state'] !== \App\Services\ServiceSchedule::STATE_NONE)
        <div role="progressbar" aria-label="ما مضى من دورة الصيانة" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $width }}"><span style="width: {{ $width }}%"></span></div>
    @endif
</div>
