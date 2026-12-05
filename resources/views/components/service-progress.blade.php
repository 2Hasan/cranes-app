@php
    $schedule = app(\App\Services\ServiceSchedule::class);
    $status = $schedule->for($record);
    $colors = [
        \App\Services\ServiceSchedule::STATE_LATE => '#e5484d',
        \App\Services\ServiceSchedule::STATE_SOON => '#f59e0b',
        \App\Services\ServiceSchedule::STATE_OK => '#10b981',
        \App\Services\ServiceSchedule::STATE_NONE => '#94a3b8',
    ];
@endphp

<div class="space-y-2">
    @forelse ($status['plans'] as $plan)
        @php
            $hasCycle = $plan['state'] !== \App\Services\ServiceSchedule::STATE_NONE;
            $progress = max($plan['date_progress'] ?? 0, $plan['km_progress'] ?? 0);
            $width = $plan['state'] === \App\Services\ServiceSchedule::STATE_LATE ? 100 : (int) round($progress * 100);
        @endphp

        <div class="space-y-1">
            <p class="text-sm" style="color: {{ $colors[$plan['state']] }}; font-weight: 600;">
                {{ $plan['name'] }}: {{ $schedule->summary($plan) }}
            </p>

            @if ($hasCycle)
                <div style="height: 6px; border-radius: 3px; background: rgba(148, 163, 184, 0.25); overflow: hidden;" role="progressbar" aria-label="{{ $plan['name'] }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $width }}">
                    <div style="height: 100%; width: {{ $width }}%; border-radius: 3px; background: {{ $colors[$plan['state']] }};"></div>
                </div>
            @endif
        </div>
    @empty
        <p class="text-sm" style="color: {{ $colors[\App\Services\ServiceSchedule::STATE_NONE] }};">لا توجد خطط صيانة</p>
    @endforelse
</div>
