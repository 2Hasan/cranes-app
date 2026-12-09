<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Tires\TireTransferResource;
use App\Services\TireStock;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class TireBalanceOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 2;

    public static function canView(): bool
    {
        return auth()->user()?->hasAnyPermission(TireTransferResource::PERMISSIONS) ?? false;
    }

    protected function getColumns(): int|array
    {
        return ['default' => 2, 'md' => 3];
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
