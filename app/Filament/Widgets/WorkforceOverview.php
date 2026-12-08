<?php

namespace App\Filament\Widgets;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Models\CoverAssignment;
use App\Models\Employee;
use App\Models\EmployeeGroupAssignment;
use App\Models\LeaveRequest;
use App\Models\PointsLedgerEntry;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use Carbon\CarbonImmutable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Live workforce figures for the dashboard. Every number is read from the data at the time of rendering.
 */
class WorkforceOverview extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return auth()->user()?->can('employees.view') ?? false;
    }

    /** @return array<Stat> */
    protected function getStats(): array
    {
        $today = CarbonImmutable::today();
        $date = $today->toDateString();

        $onLeaveIds = LeaveRequest::query()
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->pluck('employee_id');

        $memberIds = EmployeeGroupAssignment::query()
            ->whereDate('starts_on', '<=', $date)
            ->where(fn ($open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $date))
            ->pluck('employee_id')
            ->unique();

        $availableNow = $memberIds->diff($onLeaveIds)->count();

        $overtimeThisMonth = (float) CoverAssignment::query()
            ->approved()
            ->whereBetween('work_date', [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()])
            ->sum('hours');

        $pendingApprovals = LeaveRequest::query()->where('status', LeaveRequest::STATUS_REQUESTED)->count()
            + PointsLedgerEntry::query()->where('status', PointsLedgerEntry::STATUS_PENDING)->count();

        return [
            Stat::make('إجمالي الموظفين', Employee::query()->where('status', EmployeeStatus::Active)->count()),
            Stat::make('موظفو النوبات', Employee::query()->shift()->where('status', EmployeeStatus::Active)->count()),
            Stat::make('موظفو النهار', Employee::query()->where('work_type', WorkType::Day)->where('status', EmployeeStatus::Active)->count()),
            Stat::make('المتاحون الآن', $availableNow),
            Stat::make('في إجازة الآن', $onLeaveIds->unique()->count()),
            Stat::make('طلبات بانتظار الاعتماد', $pendingApprovals),
            Stat::make('ساعات العمل الإضافي هذا الشهر', number_format($overtimeThisMonth, 2)),
            ...$this->availablePerShift($date),
        ];
    }

    /**
     * Scheduled people per shift today, from the approved rosters. Someone on leave is not scheduled, so they
     * are not counted.
     *
     * @return list<Stat>
     */
    private function availablePerShift(string $date): array
    {
        return ShiftType::query()
            ->orderBy('id')
            ->get()
            ->map(fn (ShiftType $shift): Stat => Stat::make('نوبة '.$shift->name, RosterEntry::query()
                ->where('shift_type_id', $shift->getKey())
                ->whereDate('work_date', $date)
                ->where('status', RosterEntry::STATUS_SCHEDULED)
                ->whereHas('version', fn ($versions) => $versions->where('status', RosterVersion::STATUS_APPROVED))
                ->count())
                ->description('متاح اليوم من الجدول المعتمد'))
            ->all();
    }
}
