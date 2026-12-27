{{-- The cycle each group follows and what it is on the first day of a new roster. Needs: $groups (GroupRotation::own()). --}}
<div>
    @foreach ($groups as $row)
        <div class="ui-row">
            <b class="ui-letter">{{ $row['group'] }}</b>
            @if ($row['cycle'] === null)
                <span class="ui-muted">بلا نمط، وتُوضع على نمط أكثر المجموعات</span>
            @else
                <span>{{ $row['cycle'] }}</span>
                <span class="ui-row-end"><span class="ui-chip kind-{{ $row['kind'] }}">{{ $row['first'] }}</span></span>
            @endif
        </div>
    @endforeach
</div>
