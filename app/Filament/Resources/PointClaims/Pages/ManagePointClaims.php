<?php

namespace App\Filament\Resources\PointClaims\Pages;

use App\Filament\Resources\PointClaims\PointClaimResource;
use App\Services\RewardService;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;

class ManagePointClaims extends ManageRecords
{
    protected static string $resource = PointClaimResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            Action::make('refreshEligibility')
                ->label('تحديث الاستحقاقات')
                ->color('gray')
                ->icon('heroicon-o-arrow-path')
                ->action(function (): void {
                    $opened = app(RewardService::class)->refreshAllEligibility(CarbonImmutable::today());

                    Notification::make()
                        ->title($opened > 0 ? 'فُتحت '.$opened.' مكافأة مستحقة' : 'لا توجد مكافآت مستحقة جديدة')
                        ->success()
                        ->send();
                }),
        ];
    }
}
