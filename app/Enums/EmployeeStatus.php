<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EmployeeStatus: string implements HasColor, HasLabel
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Left = 'left';

    public function getLabel(): string
    {
        return match ($this) {
            self::Active => 'على رأس العمل',
            self::Suspended => 'موقوف',
            self::Left => 'منتهية خدمته',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::Suspended => 'warning',
            self::Left => 'gray',
        };
    }
}
