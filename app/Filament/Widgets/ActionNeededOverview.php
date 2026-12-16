<?php

namespace App\Filament\Widgets;

use App\Enums\FaultSeverity;
use App\Enums\FaultStatus;
use App\Filament\Resources\Cranes\CraneResource;
use App\Filament\Resources\LeaveRequests\LeaveRequestResource;
use App\Filament\Resources\PointsEntries\PointsEntryResource;
use App\Models\Crane;
use App\Models\Fault;
use App\Models\LeaveRequest;
use App\Models\PointsLedgerEntry;
use App\Services\ServiceSchedule;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * The figures that need a decision: leaves and points waiting for approval, and cranes that are late for service or
 * have serious open faults. They open the home page, in the largest cards. Each figure shows only to a user who can
 * see its area.
 */
class ActionNeededOverview extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return (auth()->user()?->can('employees.view') ?? false) || (auth()->user()?->can('crane.view') ?? false);
    }

    /** @return int|array<string, int|null> */
    protected function getColumns(): int|array
    {
        return ['default' => 1, 'md' => 2];
    }

    /** @return array<Stat> */
    protected function getStats(): array
    {
        $stats = [];

        if (auth()->user()?->can('employees.view')) {
            $pendingLeaves = LeaveRequest::query()->where('status', LeaveRequest::STATUS_REQUESTED)->count();
            $pendingPoints = PointsLedgerEntry::query()->where('status', PointsLedgerEntry::STATUS_PENDING)->count();

            $stats[] = Stat::make('إجازات بانتظار الاعتماد', $pendingLeaves)
                ->icon('heroicon-o-inbox-arrow-down')
                ->color($pendingLeaves > 0 ? 'warning' : 'gray')
                ->url(LeaveRequestResource::canViewAny() ? LeaveRequestResource::getUrl() : null);

            $stats[] = Stat::make('إضافات النقاط بانتظار الاعتماد', $pendingPoints)
                ->icon('heroicon-o-star')
                ->color($pendingPoints > 0 ? 'warning' : 'gray')
                ->url(PointsEntryResource::canViewAny() ? PointsEntryResource::getUrl() : null);
        }

        if (auth()->user()?->can('crane.view')) {
            $cranes = Crane::query()->visibleTo(auth()->user());

            $late = 0;
            foreach ((clone $cranes)->get() as $crane) {
                $late += app(ServiceSchedule::class)->for($crane)['state'] === ServiceSchedule::STATE_LATE ? 1 : 0;
            }

            $criticalFaults = Fault::query()
                ->whereIn('crane_id', (clone $cranes)->select('id'))
                ->whereIn('status', [FaultStatus::Open, FaultStatus::InProgress])
                ->whereIn('severity', [FaultSeverity::High, FaultSeverity::Critical])
                ->count();

            $stats[] = Stat::make('صيانة متأخرة', $late)
                ->description('تحتاج صيانة فوراً')
                ->icon('heroicon-o-exclamation-triangle')
                ->color($late > 0 ? 'danger' : 'success')
                ->url(CraneResource::getUrl('index').'?filters[service][value]=late');

            $stats[] = Stat::make('أعطال مفتوحة مهمة', $criticalFaults)
                ->description('عالية أو حرجة ولم تُحل')
                ->icon('heroicon-o-bolt')
                ->color($criticalFaults > 0 ? 'danger' : 'success')
                ->url(CraneResource::getUrl('index').'?filters[faults][value]=open');
        }

        return $stats;
    }
}
