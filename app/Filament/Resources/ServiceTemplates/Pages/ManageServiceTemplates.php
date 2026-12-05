<?php

namespace App\Filament\Resources\ServiceTemplates\Pages;

use App\Filament\Resources\ServiceTemplates\ServiceTemplateResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageServiceTemplates extends ManageRecords
{
    protected static string $resource = ServiceTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('قالب جديد'),
        ];
    }
}
