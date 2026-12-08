<?php

namespace App\Filament\Resources\DayStaff\Pages;

use App\Filament\Resources\DayStaff\DayStaffResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageDayStaff extends ManageRecords
{
    protected static string $resource = DayStaffResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('موظف نهاري جديد')
                ->using(fn (array $data) => DayStaffResource::save(null, $data)),
        ];
    }
}
