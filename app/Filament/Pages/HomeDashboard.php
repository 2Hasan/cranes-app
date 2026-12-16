<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\ActionNeededOverview;
use App\Filament\Widgets\CraneStatsOverview;
use App\Filament\Widgets\TireBalanceOverview;
use App\Filament\Widgets\WorkforceOverview;
use Filament\Pages\Dashboard;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Widgets\AccountWidget;

/**
 * The home page. The figures are grouped by topic: what needs a decision comes first, in the largest cards, and the
 * figures that only inform come after, in smaller cards. A group is hidden from a user who cannot see any of its figures.
 */
class HomeDashboard extends Dashboard
{
    public function getWidgetsContentComponent(): Component
    {
        return Grid::make(1)->schema([
            ...$this->getWidgetsSchemaComponents([AccountWidget::class]),
            ...$this->group('يحتاج قرارك الآن', [ActionNeededOverview::class]),
            ...$this->group('الموظفون والنوبات', [WorkforceOverview::class]),
            ...$this->group('حالة الرافعات', [CraneStatsOverview::class]),
            ...$this->group('مخزون الإطارات', [TireBalanceOverview::class]),
        ]);
    }

    /**
     * One titled group of widgets, or nothing when the user sees none of them.
     *
     * @param  list<class-string>  $widgets
     * @return list<Component>
     */
    private function group(string $title, array $widgets): array
    {
        $components = $this->getWidgetsSchemaComponents($widgets);

        return $components === [] ? [] : [Section::make($title)->schema($components)];
    }
}
