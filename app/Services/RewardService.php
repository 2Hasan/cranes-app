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
 * Approval takes the points and credits the leave in one transaction, both keyed to the claim.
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

    public function approve(PointClaim $claim, User $by, ?string $note = null): PointClaim
    {
        return DB::transaction(function () use ($claim, $by, $note): PointClaim {
            $locked = PointClaim::query()->whereKey($claim->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== PointClaim::STATUS_REQUESTED) {
                throw ValidationException::withMessages(['status' => 'لا يمكن اعتماد مكافأة بهذه الحالة.']);
            }

            $employee = $locked->employee;
            $rule = $locked->rule;

            $this->points->redeem(
                employee: $employee,
                points: (int) $locked->points_snapshot,
                key: "claim:{$locked->getKey()}:redeem",
                by: $by,
                reason: 'استبدال نقاط بمكافأة: '.$rule->name,
            );

            if ($rule->reward_type === RewardRule::TYPE_LEAVE_DAYS && $rule->reward_days) {
                $type = $rule->leaveType ?? LeaveType::query()->where('code', 'extra')->firstOrFail();

                $this->ledger->post(
                    employee: $employee,
                    type: $type,
                    kind: LeaveLedgerEntry::KIND_REWARD_CREDIT,
                    amount: (int) $rule->reward_days,
                    key: "claim:{$locked->getKey()}:credit",
                    reason: 'مكافأة نقاط: '.$rule->name,
                    by: $by,
                    sourceType: PointClaim::class,
                    sourceId: $locked->getKey(),
                );
            }

            $locked->update([
                'status' => PointClaim::STATUS_APPROVED,
                'decided_by' => $by->getKey(),
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            $this->audit->record(action: 'reward.approve', subject: $locked, after: ['rule' => $rule->name], reason: $note);

            return $locked;
        });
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
}
