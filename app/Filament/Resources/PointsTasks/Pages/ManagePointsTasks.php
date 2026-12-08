<?php

namespace App\Filament\Resources\PointsTasks\Pages;

use App\Filament\Resources\PointsTasks\PointsTaskResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePointsTasks extends ManageRecords
{
    protected static string $resource = PointsTaskResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('مهمة جديدة'),
        ];
    }
}
