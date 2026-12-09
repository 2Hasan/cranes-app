<?php

namespace App\Enums;

use Filament\Support\Contracts\Collapsible;
use Filament\Support\Contracts\HasLabel;

/**
 * The sidebar groups of the admin panel, listed in the order they appear.
 *
 * Every group can be collapsed and starts collapsed, so the sidebar shows only its headings until an admin opens one.
 */
enum AdminNavigation: string implements Collapsible, HasLabel
{
    case Rosters = 'rosters';
    case People = 'people';
    case Leave = 'leave';
    case Points = 'points';
    case Equipment = 'equipment';
    case Reports = 'reports';
    case System = 'system';

    public function getLabel(): string
    {
        return match ($this) {
            self::Rosters => 'الجداول',
            self::People => 'الموظفون والتنظيم',
            self::Leave => 'الإجازات',
            self::Points => 'النقاط والمكافآت',
            self::Equipment => 'الرافعات والمطاط',
            self::Reports => 'التقارير',
            self::System => 'النظام',
        };
    }

    public function isCollapsible(): bool
    {
        return true;
    }

    public function isCollapsed(): bool
    {
        return true;
    }
}
