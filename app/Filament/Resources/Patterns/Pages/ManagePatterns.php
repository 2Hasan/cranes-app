<?php

namespace App\Filament\Resources\Patterns\Pages;

use App\Filament\Resources\Patterns\PatternResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePatterns extends ManageRecords
{
    protected static string $resource = PatternResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('نمط جديد')
                ->schema(PatternResource::components())
                ->using(fn (array $data) => PatternResource::save(null, $data)),
        ];
    }
}
