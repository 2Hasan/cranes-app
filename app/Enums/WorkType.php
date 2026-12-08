<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum WorkType: string implements HasLabel
{
    case Shift = 'shift';
    case Day = 'day';

    public function getLabel(): string
    {
        return match ($this) {
            self::Shift => 'نوبات',
            self::Day => 'نهاري ثابت',
        };
    }
}
