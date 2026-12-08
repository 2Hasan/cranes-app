<?php

namespace App\Filament\Resources\WorkGroups\Pages;

use App\Filament\Resources\WorkGroups\WorkGroupResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageWorkGroups extends ManageRecords
{
    protected static string $resource = WorkGroupResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('مجموعة جديدة')
                ->visible(fn (): bool => auth()->user()?->can('groups.manage') ?? false),
        ];
    }
}
