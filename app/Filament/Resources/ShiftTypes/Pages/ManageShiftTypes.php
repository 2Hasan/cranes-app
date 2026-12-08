<?php

namespace App\Filament\Resources\ShiftTypes\Pages;

use App\Filament\Resources\ShiftTypes\ShiftTypeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageShiftTypes extends ManageRecords
{
    protected static string $resource = ShiftTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('نوع نوبة جديد'),
        ];
    }
}
