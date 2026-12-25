<?php

namespace App\Services;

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
        $approvers = User::query()->permission('leave.approve')->where('is_active', true)->get()
            ->filter(fn (User $user): bool => $request->leaveType->canBeDecidedBy($user));

        $this->send($approvers, 'طلب إجازة جديد', "{$request->employee->full_name} — {$request->leaveType->label()}", '/admin/leave-requests');
    }

    public function leaveDecided(LeaveRequest $request): void
    {
        $user = $request->employee->user;

        if ($user === null) {
            return;
        }

        $this->send(collect([$user]), 'قرار طلب الإجازة', "{$request->leaveType->label()}: ".LeaveRequest::statusLabel($request->status), '/me/my-dashboard');
    }

    public function rewardEligible(PointClaim $claim): void
    {
        $recipients = User::query()->permission('rewards.approve')->where('is_active', true)->get();

        if ($claim->employee->user !== null) {
            $recipients->push($claim->employee->user);
        }

        $this->send($recipients, 'مكافأة مستحقة', "{$claim->employee->full_name} — {$claim->rule->name}", '/admin/point-claims');
    }

    /** @param  list<int>  $employeeIds  Those the approval concerns. */
    public function rosterApproved(RosterVersion $version, array $employeeIds): void
    {
        $roster = $version->roster;

        $users = User::query()
            ->where('is_active', true)
            ->whereHas('employee', fn ($employees) => $employees->whereKey($employeeIds))
            ->get();

        $this->send(
            $users,
            $version->version_no === 1 ? 'جدول نوبات جديد' : 'تغيّرت نوباتك',
            "جدول النوبات من {$roster->period_start->format('j/n')} إلى {$roster->period_end->format('j/n/Y')}",
            '/me/my-dashboard',
        );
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
