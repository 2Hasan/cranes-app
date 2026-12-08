<?php

namespace App\Filament\Resources\CallSigns\Pages;

use App\Filament\Resources\CallSigns\CallSignResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCallSigns extends ManageRecords
{
    protected static string $resource = CallSignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('نداء جديد'),
        ];
    }
}
