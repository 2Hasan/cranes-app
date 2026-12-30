<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveType;
use App\Models\PointClaim;
use App\Models\RewardRule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reward claims: eligible when the points are there, requested by the employee, approved by a supervisor.
 * Approval takes the points and credits the leave in one transaction, both keyed to the claim, or does neither.
 */
class RewardService
{
    public function __construct(
        private PointsService $points,
        private LeaveLedger $ledger,
        private AuditLogger $audit,
    ) {}

    /**
     * Opens an eligible claim for every rule in force that the employee's balance now reaches, unless an open one exists.
     *
     * @return Collection<int, PointClaim>
     */
    public function refreshEligibility(Employee $employee, CarbonImmutable $today): Collection
    {
        $available = $this->points->balance($employee);

        return RewardRule::query()
            ->inForce($today)
            ->where('points_required', '<=', $available)
            ->get()
            ->filter(fn (RewardRule $rule): bool => ! PointClaim::query()
                ->where('employee_id', $employee->getKey())
                ->where('reward_rule_id', $rule->getKey())
                ->whereIn('status', [PointClaim::STATUS_ELIGIBLE, PointClaim::STATUS_REQUESTED])
                ->exists())
            ->map(function (RewardRule $rule) use ($employee): PointClaim {
                $claim = PointClaim::query()->create([
                    'employee_id' => $employee->getKey(),
                    'reward_rule_id' => $rule->getKey(),
                    'status' => PointClaim::STATUS_ELIGIBLE,
                    'points_snapshot' => $rule->points_required,
                ]);

                app(WorkforceNotifier::class)->rewardEligible($claim->load(['employee.user', 'rule']));

                return $claim;
            })
            ->values();
    }

    /**
     * Runs the eligibility check for every employee. Used once to catch up on points that were approved before
     * the check ran on approval, and whenever the rules change. Returns how many claims were opened.
     */
    public function refreshAllEligibility(CarbonImmutable $today): int
    {
        $opened = 0;

        Employee::query()
            ->orderBy('id')
            ->chunkById(200, function ($employees) use ($today, &$opened): void {
                foreach ($employees as $employee) {
                    $opened += $this->refreshEligibility($employee, $today)->count();
                }
            });

        return $opened;
    }

    /**
     * Withdraws the open claims that the employee's balance no longer covers, after points were taken back.
     * Returns how many claims were withdrawn.
     */
    public function withdrawUncovered(Employee $employee, User $by): int
    {
        $available = $this->points->balance($employee);

        $claims = PointClaim::query()
            ->where('employee_id', $employee->getKey())
            ->whereIn('status', [PointClaim::STATUS_ELIGIBLE, PointClaim::STATUS_REQUESTED])
            ->where('points_snapshot', '>', $available)
            ->get();

        foreach ($claims as $claim) {
            $claim->update([
                'status' => PointClaim::STATUS_REJECTED,
                'decided_by' => $by->getKey(),
                'decided_at' => now(),
                'decision_note' => 'أُلغي الاستحقاق لأن النقاط لم تعد تكفيه بعد عكس إضافة.',
            ]);

            $this->audit->record(action: 'reward.withdraw', subject: $claim);
        }

        return $claims->count();
    }

    public function request(PointClaim $claim): PointClaim
    {
        if ($claim->status !== PointClaim::STATUS_ELIGIBLE) {
            throw ValidationException::withMessages(['status' => 'هذه المكافأة ليست مستحقة للطلب.']);
        }

        $claim->update(['status' => PointClaim::STATUS_REQUESTED, 'requested_at' => now()]);

        $this->audit->record(action: 'reward.request', subject: $claim);

        return $claim;
    }

    /** @param  int|null  $days  The days of leave, for a rule that was saved without them. */
    public function approve(PointClaim $claim, User $by, ?string $note = null, ?int $days = null): PointClaim
    {
        return DB::transaction(function () use ($claim, $by, $note, $days): PointClaim {
            $locked = PointClaim::query()->whereKey($claim->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== PointClaim::STATUS_REQUESTED) {
                throw ValidationException::withMessages(['status' => 'لا يمكن اعتماد مكافأة بهذه الحالة.']);
            }

            $employee = $locked->employee;
            $rule = $locked->rule;

            $isCompleted = $this->completeDays($rule, $days);

            $this->points->redeem(
                employee: $employee,
                points: (int) $locked->points_snapshot,
                key: "claim:{$locked->getKey()}:redeem",
                by: $by,
                reason: 'استبدال نقاط بمكافأة: '.$rule->name,
            );

            if ($rule->givesLeave()) {
                $this->addLeave($locked, $by);
            }

            $locked->update([
                'status' => PointClaim::STATUS_APPROVED,
                'decided_by' => $by->getKey(),
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            $this->audit->record(action: 'reward.approve', subject: $locked, after: ['rule' => $rule->name], reason: $note);

            if ($isCompleted) {
                $this->creditApprovedBefore($rule, $by);
            }

            return $locked;
        });
    }

    /**
     * Adds the days of a reward that was approved while its rule had none, so its points were taken for nothing.
     *
     * @param  int|null  $days  The days of leave, for a rule that still has none.
     */
    public function credit(PointClaim $claim, User $by, ?int $days = null): PointClaim
    {
        return DB::transaction(function () use ($claim, $by, $days): PointClaim {
            $locked = PointClaim::query()->whereKey($claim->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isMissingLeaveCredit()) {
                throw ValidationException::withMessages(['status' => 'لا توجد أيام تُضاف: المكافأة غير معتمدة، أو ليست أيام إجازة، أو أُضيفت أيامها من قبل.']);
            }

            $isCompleted = $this->completeDays($locked->rule, $days);
            $this->addLeave($locked, $by);

            $this->audit->record(action: 'reward.credit', subject: $locked, after: ['rule' => $locked->rule->name, 'days' => $locked->rule->reward_days]);

            if ($isCompleted) {
                $this->creditApprovedBefore($locked->rule, $by);
            }

            return $locked;
        });
    }

    /**
     * Adds the days of every reward that was approved while the rule had none, once the rule has them.
     * Returns how many rewards were added to a balance.
     */
    public function creditApprovedBefore(RewardRule $rule, User $by): int
    {
        if (! $rule->givesLeave() || $rule->isMissingDays()) {
            return 0;
        }

        return PointClaim::query()
            ->where('reward_rule_id', $rule->getKey())
            ->where('status', PointClaim::STATUS_APPROVED)
            ->whereDoesntHave('leaveCredit')
            ->whereHas('employee', fn ($employees) => $employees->withoutTrashed())
            ->orderBy('id')
            ->get()
            ->each(fn (PointClaim $claim): PointClaim => $this->credit($claim, $by))
            ->count();
    }

    /** The balance a rule's days go to: the one chosen on the rule, or extra leave. */
    public function leaveTypeOf(RewardRule $rule): LeaveType
    {
        return $rule->leaveType ?? LeaveType::query()->where('code', 'extra')->firstOrFail();
    }

    public function reject(PointClaim $claim, User $by, string $reason): PointClaim
    {
        if ($claim->status !== PointClaim::STATUS_REQUESTED || blank($reason)) {
            throw ValidationException::withMessages(['status' => 'اكتب سبب الرفض، ولا يُرفض إلا طلب مُقدَّم.']);
        }

        $claim->update([
            'status' => PointClaim::STATUS_REJECTED,
            'decided_by' => $by->getKey(),
            'decided_at' => now(),
            'decision_note' => $reason,
        ]);

        $this->audit->record(action: 'reward.reject', subject: $claim, reason: $reason);

        return $claim;
    }

    /**
     * Saves the days on a leave rule that has none, so they are asked for once. Without them the reward is refused:
     * points are never taken for a leave reward that would add nothing. Returns whether the days were saved now.
     */
    private function completeDays(RewardRule $rule, ?int $days): bool
    {
        if (! $rule->isMissingDays()) {
            return false;
        }

        if ((int) $days < 1) {
            throw ValidationException::withMessages([
                'reward_days' => "المكافأة «{$rule->name}» ليس فيها عدد أيام. اكتب عدد أيام الإجازة ثم أعد المحاولة.",
            ]);
        }

        $rule->update(['reward_days' => $days]);

        $this->audit->record(action: 'reward.rule_days', subject: $rule, after: ['rule' => $rule->name, 'days' => $days]);

        return true;
    }

    private function addLeave(PointClaim $claim, User $by): void
    {
        $this->ledger->post(
            employee: $claim->employee,
            type: $this->leaveTypeOf($claim->rule),
            kind: LeaveLedgerEntry::KIND_REWARD_CREDIT,
            amount: (int) $claim->rule->reward_days,
            key: "claim:{$claim->getKey()}:credit",
            reason: 'مكافأة نقاط: '.$claim->rule->name,
            by: $by,
            sourceType: PointClaim::class,
            sourceId: $claim->getKey(),
        );
    }
}
