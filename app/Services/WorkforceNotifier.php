<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PointClaim;
use App\Models\Roster;
use App\Models\RosterVersion;
use App\Models\User;
use App\Notifications\WorkforceNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * The only push notifications the workforce area sends: leave submitted and decided, reward due,
 * understaffed shifts, and approved rosters. Sending never fails the action that caused it.
 */
class WorkforceNotifier
{
    public function leaveSubmitted(LeaveRequest $request): void
    {
        $approvers = User::query()->permission('leave.approve')->where('is_active', true)->get();

        $this->send($approvers, 'طلب إجازة جديد', "{$request->employee->full_name} — {$request->leaveType->name}", '/admin/leave-requests');
    }

    public function leaveDecided(LeaveRequest $request): void
    {
        $user = $request->employee->user;

        if ($user === null) {
            return;
        }

        $this->send(collect([$user]), 'قرار طلب الإجازة', "حالة طلبك: {$request->status}", null);
    }

    public function rewardEligible(PointClaim $claim): void
    {
        $recipients = User::query()->permission('rewards.approve')->where('is_active', true)->get();

        if ($claim->employee->user !== null) {
            $recipients->push($claim->employee->user);
        }

        $this->send($recipients, 'مكافأة مستحقة', "{$claim->employee->full_name} — {$claim->rule->name}", '/admin/point-claims');
    }

    public function rosterApproved(RosterVersion $version): void
    {
        $roster = $version->roster;

        $employeeIds = Employee::query()
            ->whereHas('groupAssignments', fn ($assignments) => $assignments->where('work_group_id', $roster->work_group_id))
            ->whereNotNull('user_id')
            ->pluck('user_id');

        $members = User::query()->whereIn('id', $employeeIds)->get();

        $this->send($members, 'تم اعتماد الجدول', "جدول {$roster->group->name} للفترة {$roster->period_start->format('Y-m-d')}", null);
    }

    /**
     * @param  list<array{date: string, shift: string, count: int, minimum: int}>  $shortages
     */
    public function understaffed(Roster $roster, array $shortages): void
    {
        if ($shortages === []) {
            return;
        }

        $supervisors = User::query()->permission('rosters.approve')->where('is_active', true)->get();

        $this->send($supervisors, 'نقص في عدد الموظفين', "{$roster->group->name}: ".count($shortages).' نوبة دون الحد الأدنى', '/admin/rosters');
    }

    /**
     * @param  Collection<int, User>|array<int, User>  $recipients
     */
    private function send($recipients, string $title, string $body, ?string $url): void
    {
        try {
            Notification::send($recipients, new WorkforceNotification($title, $body, $url));
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
