{{-- What stands against the roster before it is approved. Needs: $blocks, $warnings, $changes and $isFirst (true for a
     first approval, false for changes to an approved roster, null when nothing is being approved), and $signs with
     changes (as RosterChanges counts them). --}}
<div class="ui-stack">
    @if ($isFirst === true)
        <p>يُعتمد جدول كل المجموعات معاً، فيظهر في جدول المشاركة ويصل إشعار للموظفين.</p>
    @elseif ($isFirst === false)
        <div>
            <h3 class="ui-heading">التعديلات ({{ count($changes) + $signs }})</h3>
            @include('filament.rosters.changes')
        </div>
    @endif

    @if ($blocks !== [])
        <div class="ui-note is-danger">
            <div>
                <p><b>تمنع الاعتماد، عدّلها أولاً ({{ count($blocks) }})</b></p>
                <ul>@foreach ($blocks as $line)<li>{{ $line }}</li>@endforeach</ul>
            </div>
        </div>
    @endif

    @if ($warnings !== [])
        <div class="ui-note">
            <div>
                <p><b>تنبيهات ({{ count($warnings) }})</b></p>
                <ul>@foreach ($warnings as $line)<li>{{ $line }}</li>@endforeach</ul>
            </div>
        </div>
    @endif

    @if ($blocks === [] && $warnings === [])
        <p class="ui-ok">لا توجد مخالفات لقواعد الراحة ولا نقص عن الحد الأدنى.</p>
    @endif
</div>
