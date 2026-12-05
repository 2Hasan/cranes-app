<?php

namespace App\Filament\Resources\Cranes\RelationManagers;

use App\Filament\Resources\Cranes\Schemas\ServicePlanForm;
use App\Models\ServicePlan;
use App\Services\ServiceSchedule;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ServicePlansRelationManager extends RelationManager
{
    protected static string $relationship = 'servicePlans';

    protected static ?string $title = 'خطط الصيانة';

    /**
     * The crane's view page is read-only by default, which would hide these actions.
     * Each action checks its own permission instead.
     */
    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components(ServicePlanForm::components());
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Split::make([
                    Stack::make([
                        TextColumn::make('name')
                            ->label('السيرفس')
                            ->weight('bold'),
                        TextColumn::make('interval')
                            ->label('الدورة')
                            ->state(fn (ServicePlan $record): string => app(ServiceSchedule::class)->intervalText(
                                $record->interval_days,
                                $record->interval_km,
                            ))
                            ->size('sm')
                            ->color('gray'),
                    ]),
                    Stack::make([
                        TextColumn::make('status')
                            ->label('الحالة')
                            ->state(fn (ServicePlan $record): string => $this->statusLabel($record))
                            ->badge()
                            ->color(fn (ServicePlan $record): string => $this->statusColor($record))
                            ->alignEnd(),
                        TextColumn::make('next_due')
                            ->label('الموعد القادم')
                            ->state(fn (ServicePlan $record): string => app(ServiceSchedule::class)->summary($this->schedule($record)))
                            ->size('sm')
                            ->color('gray')
                            ->alignEnd(),
                    ]),
                ]),
            ])
            ->emptyStateHeading('لا توجد خطط صيانة')
            ->emptyStateDescription('أضف سيرفس لهذه الرافعة، أو اختره من القوالب الجاهزة.')
            ->headerActions([
                CreateAction::make()
                    ->label('إضافة سيرفس')
                    ->modalHeading('إضافة سيرفس')
                    ->modalSubmitActionLabel('حفظ')
                    ->visible(fn (): bool => auth()->user()?->can('crane.manage') ?? false),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalHeading('تعديل السيرفس')
                    ->modalSubmitActionLabel('حفظ')
                    ->visible(fn (): bool => auth()->user()?->can('crane.manage') ?? false),
                DeleteAction::make()
                    ->label('حذف')
                    ->modalHeading('حذف السيرفس')
                    ->modalDescription('سجلات الصيانة التي تمت بهذا السيرفس تبقى في السجل، لكن بدون ربط بالسيرفس.')
                    ->successNotificationTitle('تم حذف السيرفس')
                    ->visible(fn (): bool => auth()->user()?->can('crane.manage') ?? false),
            ]);
    }

    /** @return array<string, mixed> */
    private function schedule(ServicePlan $plan): array
    {
        $plan->loadMissing('serviceRecords');

        return app(ServiceSchedule::class)->forPlan($plan, $this->getOwnerRecord());
    }

    private function statusLabel(ServicePlan $plan): string
    {
        return match ($this->schedule($plan)['state']) {
            ServiceSchedule::STATE_LATE => 'متأخرة',
            ServiceSchedule::STATE_SOON => 'قريبة',
            ServiceSchedule::STATE_OK => 'مجدولة',
            default => 'غير محددة',
        };
    }

    private function statusColor(ServicePlan $plan): string
    {
        return match ($this->schedule($plan)['state']) {
            ServiceSchedule::STATE_LATE => 'danger',
            ServiceSchedule::STATE_SOON => 'warning',
            ServiceSchedule::STATE_OK => 'success',
            default => 'gray',
        };
    }
}
