<?php

namespace App\Filament\Resources\CallSignSequences\Pages;

use App\Filament\Resources\CallSignSequences\CallSignSequenceResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCallSignSequences extends ManageRecords
{
    protected static string $resource = CallSignSequenceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('تسلسل جديد')
                ->schema(CallSignSequenceResource::components())
                ->using(fn (array $data) => CallSignSequenceResource::save(null, $data)),
        ];
    }
}
