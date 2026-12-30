<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveAttachment;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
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

        $this->refuseWrongApprover($request, $by);

        $type = $request->leaveType;

        $warnings = $this->availability->warnings($request);

        if ($warnings !== [] && blank($exceptionReason)) {
            throw ValidationException::withMessages([
                'exception_reason' => collect($warnings)->pluck('message')->implode(' ').' اكتب سبب الاستثناء للاعتماد.',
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

        $this->refuseWrongApprover($request, $by);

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

    private function refuseWrongApprover(LeaveRequest $request, User $by): void
    {
        if (! $request->leaveType->canBeDecidedBy($by)) {
            throw ValidationException::withMessages(['status' => $request->leaveType->label().' يعتمدها مدير النظام فقط.']);
        }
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

                // Only what was taken: the type may have had no balance when the leave was approved.
                $deducted = (int) LeaveLedgerEntry::query()->where('idempotency_key', "leave:{$request->getKey()}:deduct")->value('amount');

                if ($deducted !== 0) {
                    $this->ledger->post(
                        employee: $request->employee,
                        type: $request->leaveType,
                        kind: LeaveLedgerEntry::KIND_REVERSAL,
                        amount: -$deducted,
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

    /** What a leave costs: the shifts it takes, or its calendar days when it takes none. */
    public function workingDays(Employee $employee, CarbonImmutable $startsOn, CarbonImmutable $endsOn): int
    {
        return $this->shiftDays($employee, $startsOn, $endsOn) ?: (int) $startsOn->diffInDays($endsOn) + 1;
    }

    /** The part of a leave's days that falls in a period, so a leave across two months is not counted whole in both. */
    public function daysWithin(LeaveRequest $leave, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $startsOn = CarbonImmutable::instance($leave->starts_on);
        $endsOn = CarbonImmutable::instance($leave->ends_on);

        if ($leave->hours !== null || ($startsOn->gte($from) && $endsOn->lte($to))) {
            return (int) $leave->days;
        }

        $first = $startsOn->max($from);
        $last = $endsOn->min($to);

        return $this->shiftDays($leave->employee, $startsOn, $endsOn) === 0
            ? (int) $first->diffInDays($last) + 1
            : $this->shiftDays($leave->employee, $first, $last);
    }

    /** The days with a shift on the employee's roster, and the days no roster reaches yet, which count in full. */
    private function shiftDays(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $entries = RosterEntry::query()
            ->whereIn('roster_version_id', RosterVersion::currentIds())
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', '>=', $from->toDateString())
            ->whereDate('work_date', '<=', $to->toDateString())
            ->get(['work_date', 'status', 'shift_type_id'])
            ->groupBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString());

        $shifts = $entries->filter(fn (Collection $day): bool => $day->contains(
            fn (RosterEntry $entry): bool => $entry->shift_type_id !== null
                && in_array($entry->status, [RosterEntry::STATUS_SCHEDULED, RosterEntry::STATUS_LEAVE], true)
        ));

        return $shifts->count() + (int) $from->diffInDays($to) + 1 - $entries->count();
    }
}
