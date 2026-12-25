<?php

namespace App\Filament;

use App\Filament\Pages\DailySheetPage;
use App\Filament\Pages\HomeDashboard;
use App\Filament\Resources\Cranes\CraneResource;
use App\Filament\Resources\LeaveRequests\LeaveRequestResource;
use App\Filament\Resources\Rosters\RosterResource;
use App\Filament\Resources\Tires\TireTransferResource;

/** The pages in the bar at the bottom of a phone: the first four of the everyday ones that the user can open. */
class PhoneNavigation
{
    private const SHOWN = 4;

    /** @return list<array{label: string, icon: string, url: string, active: bool}> */
    public static function items(): array
    {
        if (! auth()->check()) {
            return [];
        }

        return collect([
            [HomeDashboard::class, 'الرئيسية', 'heroicon-o-home', fn (): bool => HomeDashboard::canAccess()],
            [DailySheetPage::class, 'جدول اليوم', 'heroicon-o-document-text', fn (): bool => DailySheetPage::canAccess()],
            [RosterResource::class, 'الجداول', 'heroicon-o-table-cells', fn (): bool => RosterResource::canViewAny()],
            [LeaveRequestResource::class, 'الإجازات', 'heroicon-o-calendar-days', fn (): bool => LeaveRequestResource::canViewAny()],
            [CraneResource::class, 'الرافعات', 'heroicon-o-truck', fn (): bool => CraneResource::canViewAny()],
            [TireTransferResource::class, 'المطاط', 'heroicon-o-arrows-right-left', fn (): bool => TireTransferResource::canViewAny()],
        ])
            ->filter(fn (array $page): bool => $page[3]())
            ->take(self::SHOWN)
            ->map(fn (array $page): array => [
                'label' => $page[1],
                'icon' => $page[2],
                'url' => $page[0]::getUrl(),
                'active' => request()->routeIs($page[0]::getNavigationItemActiveRoutePattern()),
            ])
            ->values()
            ->all();
    }
}
