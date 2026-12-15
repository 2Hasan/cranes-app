<?php

namespace App\Filament\Widgets;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Filament\Pages\DailySheetPage;
use App\Filament\Pages\LeaveCalendarPage;
use App\Filament\Resources\LeaveRequests\LeaveRequestResource;
use App\Filament\Resources\PointsEntries\PointsEntryResource;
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
    protected static ?int $sort = -1;

    /** @return int|array<string, int|null> */
    protected function getColumns(): int|array
    {
        return ['default' => 2, 'md' => 3, 'xl' => 4];
    }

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

        $pendingLeaves = LeaveRequest::query()->where('status', LeaveRequest::STATUS_REQUESTED)->count();
        $pendingPoints = PointsLedgerEntry::query()->where('status', PointsLedgerEntry::STATUS_PENDING)->count();

        return [
            Stat::make('إجمالي الموظفين', Employee::query()->where('status', EmployeeStatus::Active)->count())
                ->icon('heroicon-o-users'),
            Stat::make('موظفو النوبات', Employee::query()->shift()->where('status', EmployeeStatus::Active)->count())
                ->icon('heroicon-o-user-group'),
            Stat::make('موظفو النهار', Employee::query()->where('work_type', WorkType::Day)->where('status', EmployeeStatus::Active)->count())
                ->icon('heroicon-o-sun'),
            Stat::make('المتاحون الآن', $availableNow)
                ->description('ليسوا في إجازة')
                ->icon('heroicon-o-check-badge'),
            Stat::make('في إجازة الآن', $onLeaveIds->unique()->count())
                ->icon('heroicon-o-calendar-days')
                ->url(LeaveCalendarPage::canAccess() ? LeaveCalendarPage::getUrl() : null),
            Stat::make('إجازات بانتظار الاعتماد', $pendingLeaves)
                ->icon('heroicon-o-inbox-arrow-down')
                ->color($pendingLeaves > 0 ? 'warning' : 'gray')
                ->url(LeaveRequestResource::canViewAny() ? LeaveRequestResource::getUrl() : null),
            Stat::make('إضافات النقاط بانتظار الاعتماد', $pendingPoints)
                ->icon('heroicon-o-star')
                ->color($pendingPoints > 0 ? 'warning' : 'gray')
                ->url(PointsEntryResource::canViewAny() ? PointsEntryResource::getUrl() : null),
            Stat::make('ساعات العمل الإضافي هذا الشهر', number_format($overtimeThisMonth, 2))
                ->icon('heroicon-o-clock'),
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
                ->description('متاح اليوم من الجدول المعتمد')
                ->icon('heroicon-o-clock')
                ->url(DailySheetPage::canAccess() ? DailySheetPage::getUrl() : null))
            ->all();
    }
}
