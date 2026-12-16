{{-- The week view: each day as the day view lays it out, one under the other. Needs: $week (from, to, days). --}}
<div class="space-y-4">
    @foreach ($week['days'] as $day)
        @include('filament.rosters.day', ['day' => $day])
    @endforeach
</div>
