<?php

namespace App\Filament\Resources\Rosters\Pages;

use App\Filament\Resources\Rosters\RosterResource;
use App\Models\WorkGroup;
use App\Services\RosterGenerator;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Carbon;

class ManageRosters extends ManageRecords
{
    protected static string $resource = RosterResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate')
                ->label('إنشاء جدول مسودة')
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => auth()->user()?->can('rosters.manage') ?? false)
                ->schema([
                    Select::make('work_group_id')
                        ->label('المجموعة')
                        ->options(fn (): array => WorkGroup::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->required()
                        ->searchable(),
                    DatePicker::make('period_start')->label('من')->native(false)->required(),
                    DatePicker::make('period_end')->label('إلى')->native(false)->required(),
                ])
                ->action(function (array $data): void {
                    $roster = app(RosterGenerator::class)->generate(
                        WorkGroup::query()->findOrFail($data['work_group_id']),
                        Carbon::parse($data['period_start'])->toImmutable(),
                        Carbon::parse($data['period_end'])->toImmutable(),
                        auth()->user(),
                    );

                    Notification::make()
                        ->title('تم إنشاء الجدول المسودة')
                        ->body('يمكنك مراجعته وتعديله قبل الاعتماد.')
                        ->success()
                        ->send();

                    $this->redirect(RosterResource::getUrl('view', ['record' => $roster]));
                }),
        ];
    }
}
