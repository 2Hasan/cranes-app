<?php

namespace App\Filament\Resources\DayStaff\Pages;

use App\Filament\Resources\DayStaff\DayStaffResource;
use App\Filament\Resources\Employees\Schemas\EmployeeForm;
use App\Models\Employee;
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
                ->using(fn (CreateAction $action, array $data): Employee => EmployeeForm::add($action, fn (): Employee => DayStaffResource::save(null, $data))),
        ];
    }
}
