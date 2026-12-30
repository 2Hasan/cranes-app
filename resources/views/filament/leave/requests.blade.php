{{-- An employee's leave requests, the newest first. Needs: $requests. Takes $empty, what to say when there are none. --}}
<section class="ui-panel">
    <h3 class="ui-heading">طلبات الإجازة</h3>
    @forelse ($requests as $leave)
        <div class="ui-row flex-nowrap">
            <span><b>{{ $leave->leaveType->label() }}</b>
                <span class="ui-muted block">{{ $leave->starts_on->format($leave->starts_on->isSameDay($leave->ends_on) ? 'j/n/Y' : 'j/n') }}@if (! $leave->starts_on->isSameDay($leave->ends_on)) – {{ $leave->ends_on->format('j/n/Y') }}@endif، {{ \App\Models\LeaveRequest::length($leave->days, $leave->hours !== null ? (float) $leave->hours : null) }}</span>
                @if (filled($leave->notes))
                    <span class="ui-muted block">{{ $leave->notes }}</span>
                @endif</span>
            <span class="ui-row-end"><x-filament::badge :color="\App\Models\LeaveRequest::statusColor($leave->status)">{{ \App\Models\LeaveRequest::statusLabel($leave->status) }}</x-filament::badge></span>
        </div>
    @empty
        <p class="ui-empty">{{ $empty ?? 'لا توجد طلبات إجازة.' }}</p>
    @endforelse
</section>
