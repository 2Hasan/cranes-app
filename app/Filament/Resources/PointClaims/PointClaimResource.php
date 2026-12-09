<?php

namespace App\Filament\Resources\PointClaims;

use App\Enums\AdminNavigation;
use App\Filament\Resources\PointClaims\Pages\ManagePointClaims;
use App\Models\PointClaim;
use App\Services\RewardService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Reward claims. Approval takes the points and credits the leave in one step; a second approval is refused.
 */
class PointClaimResource extends Resource
{
    protected static ?string $model = PointClaim::class;

    protected static ?string $modelLabel = 'استحقاق مكافأة';

    protected static ?string $pluralModelLabel = 'استحقاقات المكافآت';

    protected static ?string $navigationLabel = 'استحقاقات المكافآت';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Points;

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            PointClaim::STATUS_ELIGIBLE => 'مستحقة',
            PointClaim::STATUS_REQUESTED => 'مطلوبة',
            PointClaim::STATUS_APPROVED => 'معتمدة ومصروفة',
            PointClaim::STATUS_REJECTED => 'مرفوضة',
            default => $status,
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->query(PointClaim::query()->with(['employee', 'rule'])->latest('id'))
            ->columns([
                TextColumn::make('employee.full_name')->label('الموظف')->searchable(),
                TextColumn::make('rule.name')->label('المكافأة'),
                TextColumn::make('points_snapshot')->label('النقاط')->numeric(),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::statusLabel($state)),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->options([
                        PointClaim::STATUS_ELIGIBLE => 'مستحقة',
                        PointClaim::STATUS_REQUESTED => 'مطلوبة',
                        PointClaim::STATUS_APPROVED => 'معتمدة ومصروفة',
                        PointClaim::STATUS_REJECTED => 'مرفوضة',
                    ]),
            ])
            ->recordActions([
                Action::make('request')
                    ->label('طلب الصرف')
                    ->visible(fn (PointClaim $record): bool => $record->status === PointClaim::STATUS_ELIGIBLE
                        && (auth()->user()?->can('points.manage') ?? false))
                    ->action(function (PointClaim $record): void {
                        app(RewardService::class)->request($record);

                        Notification::make()->title('تم تقديم طلب الصرف')->success()->send();
                    }),
                Action::make('approve')
                    ->label('اعتماد وصرف')
                    ->color('success')
                    ->visible(fn (PointClaim $record): bool => $record->status === PointClaim::STATUS_REQUESTED
                        && (auth()->user()?->can('rewards.approve') ?? false))
                    ->requiresConfirmation()
                    ->action(function (PointClaim $record): void {
                        try {
                            app(RewardService::class)->approve($record, auth()->user());
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم تُصرف المكافأة')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('تم اعتماد المكافأة وصرفها')->success()->send();
                    }),
                Action::make('reject')
                    ->label('رفض')
                    ->color('danger')
                    ->visible(fn (PointClaim $record): bool => $record->status === PointClaim::STATUS_REQUESTED
                        && (auth()->user()?->can('rewards.approve') ?? false))
                    ->schema([
                        Textarea::make('reason')->label('سبب الرفض')->required()->maxLength(500),
                    ])
                    ->action(function (PointClaim $record, array $data): void {
                        try {
                            app(RewardService::class)->reject($record, auth()->user(), $data['reason']);
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُرفض')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

                            return;
                        }

                        Notification::make()->title('تم رفض الطلب')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManagePointClaims::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return (auth()->user()?->can('points.manage') ?? false) || (auth()->user()?->can('rewards.approve') ?? false);
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
