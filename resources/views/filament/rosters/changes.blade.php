{{-- Changes in words, one line for each person and day, and how many call signs changed. Needs: $changes and $signs (as
     RosterChanges gives them). --}}
@if ($signs > 0)
    <p>تغيّر النداء في {{ \App\Services\ArabicCount::shifts($signs) }}.</p>
@endif

@if ($changes === [] && $signs === 0)
    <p class="ui-muted">لا توجد فروق.</p>
@elseif ($changes !== [])
    <ul class="ui-lines">
        @foreach ($changes as $change)
            <li>
                <span><b>{{ $change['name'] }}</b> <span class="ui-muted">{{ $change['date'] }}</span></span>
                <span>من {{ $change['before'] }} إلى {{ $change['after'] }}</span>
            </li>
        @endforeach
    </ul>
@endif
