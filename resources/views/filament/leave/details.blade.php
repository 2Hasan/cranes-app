{{-- One employee's leave in detail, inside a dialog. Needs: $statement, as LeaveStatement gives it. --}}
<div class="ui-stack">
    @include('filament.leave.balances')
    @include('filament.leave.requests', ['requests' => $statement['requests']])
</div>
