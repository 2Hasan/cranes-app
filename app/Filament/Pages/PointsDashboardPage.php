<?php

namespace App\Filament\Pages;

use App\Enums\AdminNavigation;
use App\Services\PointsDashboard;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * The points dashboard: the top employees, group totals, employees close to a reward, and rewards waiting.
 */
class PointsDashboardPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTrophy;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Points;

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'points-dashboard';

    protected static ?string $navigationLabel = 'لوحة النقاط';

    protected static ?string $title = 'لوحة النقاط';

    protected string $view = 'filament.pages.points-dashboard';

    public static function canAccess(): bool
    {
        return (auth()->user()?->can('points.manage') ?? false) || (auth()->user()?->can('points.approve') ?? false);
    }

    /** @return array<string, mixed> */
    public function getDashboard(): array
    {
        return app(PointsDashboard::class)->build(CarbonImmutable::today());
    }
}
