<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Tires\TireTransferResource;
use App\Services\TireStock;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class TireBalanceOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 2;

    /** Shown only when there is a site with a balance to show, so the group on the home page does not open empty. */
    public static function canView(): bool
    {
        $canSee = auth()->user()?->hasAnyPermission(TireTransferResource::PERMISSIONS) ?? false;

        return $canSee && app(TireStock::class)->balances()->isNotEmpty();
    }

    protected function getColumns(): int|array
    {
        return ['default' => 2, 'md' => 4, 'xl' => 6];
    }

    /** @return array<Stat> */
    protected function getStats(): array
    {
        return app(TireStock::class)->balances()
            ->map(fn (array $row): Stat => Stat::make($row['site']->name, $row['balance'])
                ->description('المالك: '.$row['owner']->name)
                ->icon('heroicon-o-circle-stack')
                ->color('gray'))
            ->values()
            ->all();
    }
}
