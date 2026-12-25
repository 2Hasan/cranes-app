{{-- Changes in words, one line for each person and day. Needs: $changes (as RosterChanges gives them). --}}
@if ($changes === [])
    <p class="ui-muted">لا توجد فروق.</p>
@else
    <ul class="ui-lines">
        @foreach ($changes as $change)
            <li>
                <span><b>{{ $change['name'] }}</b> <span class="ui-muted">{{ $change['date'] }}</span></span>
                <span>من {{ $change['before'] }} إلى {{ $change['after'] }}</span>
            </li>
        @endforeach
    </ul>
@endif
