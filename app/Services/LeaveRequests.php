<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveAttachment;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\RosterEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The leave lifecycle: submit, approve, reject, cancel, and taken once the dates have passed.
 */
class LeaveRequests
{
    public function __construct(
        private LeaveLedger $ledger,
        private LeaveAvailability $availability,
        private LeaveRosterSync $roster,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<array{path: string, name: string}>  $attachments
     */
    public function submit(
        Employee $employee,
        LeaveType $type,
        CarbonImmutable $startsOn,
        CarbonImmutable $endsOn,
        ?string $notes,
        ?User $by = null,
        array $attachments = [],
        ?float $hours = null,
    ): LeaveRequest {
        $isHourly = $type->unit === 'hours';

        if ($isHourly) {
            if ($hours === null || $hours <= 0 || $hours > 24) {
                throw ValidationException::withMessages(['hours' => 'عدد الساعات يجب أن يكون بين 0.5 و24.']);
            }

            // An hourly leave is for one day. Its hours are recorded; the shift is marked on the roster as before (D-016).
            $endsOn = $startsOn;
        } elseif ($endsOn->lt($startsOn)) {
            throw ValidationException::withMessages(['ends_on' => 'تاريخ النهاية قبل تاريخ البداية.']);
        }

        $overlap = LeaveRequest::query()
            ->where('employee_id', $employee->getKey())
            ->active()
            ->overlapping($startsOn, $endsOn)
            ->exists();

        if ($overlap) {
            throw ValidationException::withMessages(['starts_on' => 'يوجد طلب إجازة نشط يتداخل مع هذه الفترة.']);
        }

        if ($type->requires_attachment && $attachments === []) {
            throw ValidationException::withMessages(['attachments' => 'هذا النوع من الإجازات يحتاج مستنداً مرفقاً.']);
        }

        return DB::transaction(function () use ($employee, $type, $startsOn, $endsOn, $notes, $by, $attachments, $isHourly, $hours): LeaveRequest {
            $request = LeaveRequest::query()->create([
                'employee_id' => $employee->getKey(),
                'leave_type_id' => $type->getKey(),
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
                'days' => $isHourly ? 0 : $this->workingDays($employee, $startsOn, $endsOn),
                'hours' => $isHourly ? round((float) $hours, 2) : null,
                'status' => LeaveRequest::STATUS_REQUESTED,
                'notes' => $notes,
                'submitted_by' => $by?->getKey(),
            ]);

            foreach ($attachments as $attachment) {
                LeaveAttachment::query()->create([
                    'leave_request_id' => $request->getKey(),
                    'path' => $attachment['path'],
                    'original_name' => $attachment['name'],
                ]);
            }

            app(WorkforceNotifier::class)->leaveSubmitted($request);

            $this->audit->record(action: 'leave.submit', subject: $request, after: [
                'type' => $type->code,
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
                'days' => $request->days,
            ]);

            return $request;
        });
    }

    public function approve(LeaveRequest $request, User $by, ?string $exceptionReason = null): LeaveRequest
    {
        if ($request->status !== LeaveRequest::STATUS_REQUESTED) {
            throw ValidationException::withMessages(['status' => 'لا يمكن اعتماد طلب بهذه الحالة.']);
        }

        $type = $request->leaveType;

        if ($type->has_balance && $request->days > 0 && $this->ledger->balance($request->employee, $type) < $request->days) {
            throw ValidationException::withMessages(['days' => 'رصيد الإجازة لا يكفي لهذا الطلب.']);
        }

        $warnings = $this->availability->warnings($request);

        if ($warnings !== [] && blank($exceptionReason)) {
            throw ValidationException::withMessages([
                'exception_reason' => 'الاعتماد يخالف '.count($warnings).' قيداً. اكتب سبب الاستثناء.',
            ]);
        }

        return DB::transaction(function () use ($request, $by, $exceptionReason, $warnings, $type): LeaveRequest {
            $request->update([
                'status' => LeaveRequest::STATUS_APPROVED,
                'decided_by' => $by->getKey(),
                'decided_at' => now(),
                'exception_reason' => $exceptionReason,
            ]);

            if ($type->has_balance && $request->days > 0) {
                $this->ledger->post(
                    employee: $request->employee,
                    type: $type,
                    kind: LeaveLedgerEntry::KIND_DEDUCTION,
                    amount: -$request->days,
                    key: "leave:{$request->getKey()}:deduct",
                    reason: 'اعتماد إجازة',
                    by: $by,
                    sourceType: LeaveRequest::class,
                    sourceId: $request->getKey(),
                );
            }

            $this->roster->apply($request, $by);

            app(WorkforceNotifier::class)->leaveDecided($request);

            $this->audit->record(
                action: 'leave.approve',
                subject: $request,
                after: ['warnings' => $warnings, 'days' => $request->days],
                reason: $exceptionReason,
            );

            return $request;
        });
    }

    public function reject(LeaveRequest $request, User $by, string $reason): LeaveRequest
    {
        if ($request->status !== LeaveRequest::STATUS_REQUESTED) {
            throw ValidationException::withMessages(['status' => 'لا يمكن رفض طلب بهذه الحالة.']);
        }

        if (blank($reason)) {
            throw ValidationException::withMessages(['decision_reason' => 'اكتب سبب الرفض.']);
        }

        return DB::transaction(function () use ($request, $by, $reason): LeaveRequest {
            $request->update([
                'status' => LeaveRequest::STATUS_REJECTED,
                'decided_by' => $by->getKey(),
                'decided_at' => now(),
                'decision_reason' => $reason,
            ]);

            $this->audit->record(action: 'leave.reject', subject: $request, reason: $reason);

            app(WorkforceNotifier::class)->leaveDecided($request);

            return $request;
        });
    }

    /**
     * Cancels a request. An approved one gives back its shifts (after a rest check) and its days.
     */
    public function cancel(LeaveRequest $request, User $by, string $reason): LeaveRequest
    {
        if (! in_array($request->status, [LeaveRequest::STATUS_REQUESTED, LeaveRequest::STATUS_APPROVED], true)) {
            throw ValidationException::withMessages(['status' => 'لا يمكن إلغاء هذا الطلب.']);
        }

        if (blank($reason)) {
            throw ValidationException::withMessages(['decision_reason' => 'اكتب سبب الإلغاء.']);
        }

        return DB::transaction(function () use ($request, $by, $reason): LeaveRequest {
            $wasApproved = $request->status === LeaveRequest::STATUS_APPROVED;

            if ($wasApproved) {
                $this->roster->release($request, $by);

                if ($request->leaveType->has_balance && $request->days > 0) {
                    $this->ledger->post(
                        employee: $request->employee,
                        type: $request->leaveType,
                        kind: LeaveLedgerEntry::KIND_REVERSAL,
                        amount: $request->days,
                        key: "leave:{$request->getKey()}:reverse",
                        reason: 'إلغاء إجازة',
                        by: $by,
                        sourceType: LeaveRequest::class,
                        sourceId: $request->getKey(),
                    );
                }
            }

            $request->update([
                'status' => LeaveRequest::STATUS_CANCELLED,
                'decided_by' => $by->getKey(),
                'decided_at' => now(),
                'decision_reason' => $reason,
            ]);

            $this->audit->record(action: 'leave.cancel', subject: $request, reason: $reason);

            return $request;
        });
    }

    /** Approved leaves whose last day has passed become taken. Returns how many changed. */
    public function markTakenDue(CarbonImmutable $today): int
    {
        $due = LeaveRequest::query()
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('ends_on', '<', $today->toDateString())
            ->get();

        foreach ($due as $request) {
            $request->update(['status' => LeaveRequest::STATUS_TAKEN]);
            $this->audit->record(action: 'leave.taken', subject: $request);
        }

        return $due->count();
    }

    /**
     * Working days in the period, from the employee's roster. Without a roster, calendar days.
     */
    public function workingDays(Employee $employee, CarbonImmutable $startsOn, CarbonImmutable $endsOn): int
    {
        $scheduled = RosterEntry::query()
            ->where('employee_id', $employee->getKey())
            ->whereBetween('work_date', [$startsOn->toDateString(), $endsOn->toDateString()])
            ->where('status', RosterEntry::STATUS_SCHEDULED)
            ->whereNotNull('shift_type_id')
            ->count();

        return $scheduled > 0 ? $scheduled : (int) $startsOn->diffInDays($endsOn) + 1;
    }
}
