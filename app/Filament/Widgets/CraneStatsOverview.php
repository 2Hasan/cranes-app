<?php

namespace App\Filament\Widgets;

use App\Enums\CraneStatus;
use App\Filament\Resources\Cranes\CraneResource;
use App\Models\Crane;
use App\Services\ServiceSchedule;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * How the cranes stand: the count by status, and the ones due for service soon. The figures that need action (late
 * service, serious open faults) are in ActionNeededOverview.
 */
class CraneStatsOverview extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return auth()->user()?->can('crane.view') ?? false;
    }

    /** @return array<Stat> */
    protected function getStats(): array
    {
        $cranes = Crane::query()->visibleTo(auth()->user());
        $cranesByStatus = (clone $cranes)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        $soon = 0;
        foreach ((clone $cranes)->get() as $crane) {
            $soon += app(ServiceSchedule::class)->for($crane)['state'] === ServiceSchedule::STATE_SOON ? 1 : 0;
        }

        return [
            Stat::make('إجمالي الرافعات', (clone $cranes)->count())
                ->icon('heroicon-o-truck')
                ->color('gray'),
            Stat::make('تعمل', $cranesByStatus[CraneStatus::Working->value] ?? 0)
                ->icon('heroicon-o-check-circle')
                ->color('success'),
            Stat::make('تحت الصيانة', $cranesByStatus[CraneStatus::UnderMaintenance->value] ?? 0)
                ->icon('heroicon-o-wrench-screwdriver')
                ->color('warning'),
            Stat::make('متوقفة', $cranesByStatus[CraneStatus::Stopped->value] ?? 0)
                ->icon('heroicon-o-pause-circle')
                ->color('gray'),
            Stat::make('صيانة قريبة', $soon)
                ->description('خلال أسبوعين أو 10% من الدورة')
                ->icon('heroicon-o-clock')
                ->color($soon > 0 ? 'warning' : 'success')
                ->url(CraneResource::getUrl('index').'?filters[service][value]=soon'),
        ];
    }

    /** @return int|array<string, int|null> */
    protected function getColumns(): int|array
    {
        return ['default' => 3, 'md' => 4, 'xl' => 5];
    }
}
