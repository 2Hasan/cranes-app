<?php

namespace App\Filament\Resources\Rosters\Pages;

use App\Filament\Resources\Rosters\RosterResource;
use App\Models\WorkGroup;
use App\Services\RosterGenerator;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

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
                    Toggle::make('fill_missing')
                        ->label('املأ الأيام الناقصة فقط (لا يُنشأ فوق جدول موجود)')
                        ->default(false),
                ])
                ->action(function (array $data): void {
                    $group = WorkGroup::query()->findOrFail($data['work_group_id']);
                    $from = Carbon::parse($data['period_start'])->toImmutable();
                    $to = Carbon::parse($data['period_end'])->toImmutable();

                    try {
                        if ($data['fill_missing'] ?? false) {
                            $rosters = app(RosterGenerator::class)->fillMissing($group, $from, $to, auth()->user());

                            Notification::make()
                                ->title('تم إنشاء '.count($rosters).' جدول مسودة للأيام الناقصة')
                                ->body('الأيام التي لها جدول لم تتغير.')
                                ->success()
                                ->send();

                            $this->redirect(RosterResource::getUrl('view', ['record' => $rosters[0]]));

                            return;
                        }

                        $roster = app(RosterGenerator::class)->generate($group, $from, $to, auth()->user());
                    } catch (ValidationException $exception) {
                        Notification::make()
                            ->title('لم يُنشأ الجدول')
                            ->body(collect($exception->errors())->flatten()->implode(' '))
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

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
