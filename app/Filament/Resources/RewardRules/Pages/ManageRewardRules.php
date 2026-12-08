<?php

namespace App\Filament\Resources\RewardRules\Pages;

use App\Filament\Resources\RewardRules\RewardRuleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageRewardRules extends ManageRecords
{
    protected static string $resource = RewardRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('قاعدة جديدة'),
        ];
    }
}
