<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The sidebar groups of the admin panel, listed in the order they appear.
 */
enum AdminNavigation: string implements HasLabel
{
    case Rosters = 'rosters';
    case People = 'people';
    case Leave = 'leave';
    case CallSigns = 'call-signs';
    case Points = 'points';
    case Reports = 'reports';
    case Cranes = 'cranes';
    case Tires = 'tires';
    case System = 'system';

    public function getLabel(): string
    {
        return match ($this) {
            self::Rosters => 'الجداول',
            self::People => 'الموظفون والتنظيم',
            self::Leave => 'الإجازات',
            self::CallSigns => 'النداءات',
            self::Points => 'النقاط والمكافآت',
            self::Reports => 'التقارير',
            self::Cranes => 'الرافعات',
            self::Tires => 'المطاط',
            self::System => 'النظام',
        };
    }
}
