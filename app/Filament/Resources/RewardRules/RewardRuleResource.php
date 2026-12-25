<?php

namespace App\Filament\Resources\RewardRules;

use App\Enums\AdminNavigation;
use App\Filament\Resources\RewardRules\Pages\ManageRewardRules;
use App\Models\LeaveType;
use App\Models\RewardRule;
use App\Services\RewardService;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class RewardRuleResource extends Resource
{
    protected static ?string $model = RewardRule::class;

    protected static ?string $modelLabel = 'قاعدة مكافأة';

    protected static ?string $pluralModelLabel = 'قواعد المكافآت';

    protected static ?string $navigationLabel = 'قواعد المكافآت';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Points;

    protected static ?int $navigationSort = 6;

    public static function form(Schema $schema): Schema
    {
        $givesLeave = fn (Get $get): bool => $get('reward_type') === RewardRule::TYPE_LEAVE_DAYS;

        return $schema->components([
            TextInput::make('name')->label('اسم المكافأة')->required()->maxLength(120),
            TextInput::make('points_required')
                ->label('النقاط المطلوبة')
                ->numeric()
                ->minValue(1)
                ->required()
                ->helperText('القيمة يحددها المدير. لا يوجد مثال مثبّت في النظام.'),
            Select::make('reward_type')
                ->label('نوع المكافأة')
                ->options([RewardRule::TYPE_LEAVE_DAYS => 'أيام إجازة إضافية', RewardRule::TYPE_VALUE => 'قيمة مالية (تُسجَّل فقط)'])
                ->default(RewardRule::TYPE_LEAVE_DAYS)
                ->live()
                ->required(),
            TextInput::make('reward_days')
                ->label('عدد أيام الإجازة')
                ->integer()
                ->minValue(1)
                ->default(1)
                ->visible($givesLeave)
                ->required()
                ->helperText('تُضاف إلى رصيد الموظف عند اعتماد المكافأة.'),
            TextInput::make('reward_value')
                ->label('قيمة المكافأة')
                ->numeric()
                ->minValue(0)
                ->hidden($givesLeave),
            Select::make('leave_type_id')
                ->label('رصيد الإجازة')
                ->options(fn (): array => LeaveType::query()->where('has_balance', true)->pluck('name', 'id')->all())
                ->visible($givesLeave)
                ->helperText('فارغ يعني الإضافية.'),
            DatePicker::make('effective_from')->label('يسري من')->native(false),
            DatePicker::make('effective_to')->label('يسري حتى')->native(false),
            Toggle::make('is_active')->label('مفعّلة')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('points_required')
            ->columns([
                TextColumn::make('name')->label('المكافأة')->weight('semibold'),
                TextColumn::make('points_required')->label('النقاط')->numeric(),
                TextColumn::make('reward_days')
                    ->label('أيام الإجازة')
                    ->state(fn (RewardRule $record): int|string|null => $record->isMissingDays() ? 'غير محددة' : ($record->givesLeave() ? $record->reward_days : null))
                    ->color(fn (int|string|null $state): ?string => is_string($state) ? 'danger' : null)
                    ->placeholder('—'),
                IconColumn::make('is_active')->label('مفعّلة')->boolean(),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('تعديل')
                    ->after(fn (RewardRule $record) => self::creditApprovedBefore($record)),
            ]);
    }

    /**
     * Once a leave rule gets the days it was saved without, the rewards already approved get theirs. A rule that was
     * for money is left alone: what it paid is added only by hand.
     */
    private static function creditApprovedBefore(RewardRule $rule): void
    {
        if ($rule->wasChanged('reward_type') || ! $rule->wasChanged('reward_days') || (int) $rule->getPrevious()['reward_days'] > 0) {
            return;
        }

        $credited = app(RewardService::class)->creditApprovedBefore($rule, auth()->user());

        if ($credited > 0) {
            Notification::make()
                ->title('أُضيفت أيام المكافآت المعتمدة من قبل إلى الرصيد')
                ->body("عدد المكافآت: {$credited}. لم يُخصم شيء من النقاط.")
                ->success()
                ->send();
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageRewardRules::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('points.manage') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('points.manage') ?? false;
    }
}
