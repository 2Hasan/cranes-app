<?php

namespace App\Filament\Resources\PointsUnmatched;

use App\Enums\AdminNavigation;
use App\Enums\EmployeeStatus;
use App\Filament\Resources\PointsUnmatched\Pages\ManagePointsUnmatched;
use App\Models\Employee;
use App\Models\PointsUnmatched;
use App\Services\TireReturnPoints;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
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
 * Tire returns recorded by an account with no linked employee. A supervisor assigns each one to an employee
 * or rejects it. Nothing is matched by employee number.
 */
class PointsUnmatchedResource extends Resource
{
    protected static ?string $model = PointsUnmatched::class;

    protected static ?string $slug = 'points-unmatched';

    protected static ?string $modelLabel = 'عملية غير مطابقة';

    protected static ?string $pluralModelLabel = 'العمليات غير المطابقة';

    protected static ?string $navigationLabel = 'غير المطابق';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Points;

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->query(PointsUnmatched::query()->with(['recorder', 'resolvedEmployee'])->latest('operation_date'))
            ->columns([
                TextColumn::make('operation_date')->label('التاريخ')->date('j/n/Y'),
                TextColumn::make('reference')->label('المرجع')->placeholder('—'),
                TextColumn::make('recorder.name')->label('سجّلها')->placeholder('—'),
                TextColumn::make('resolvedEmployee.full_name')->label('الموظف المعيّن')->placeholder('—'),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        PointsUnmatched::STATUS_OPEN => 'بانتظار الربط',
                        PointsUnmatched::STATUS_RESOLVED => 'مربوطة',
                        PointsUnmatched::STATUS_REJECTED => 'مرفوضة',
                        default => $state,
                    }),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->default(PointsUnmatched::STATUS_OPEN)
                    ->options([
                        PointsUnmatched::STATUS_OPEN => 'بانتظار الربط',
                        PointsUnmatched::STATUS_RESOLVED => 'مربوطة',
                        PointsUnmatched::STATUS_REJECTED => 'مرفوضة',
                    ]),
            ])
            ->recordActions([
                Action::make('assign')
                    ->label('ربط بموظف')
                    ->modalSubmitActionLabel('ربط')
                    ->color('success')
                    ->visible(fn (PointsUnmatched $record): bool => $record->status === PointsUnmatched::STATUS_OPEN && self::canManage())
                    ->schema([
                        Select::make('employee_id')
                            ->label('الموظف')
                            ->options(fn (): array => Employee::query()
                                ->where('status', EmployeeStatus::Active)
                                ->orderBy('full_name')
                                ->pluck('full_name', 'id')
                                ->all())
                            ->searchable()
                            ->required(),
                    ])
                    ->action(function (PointsUnmatched $record, array $data): void {
                        try {
                            app(TireReturnPoints::class)->assign(
                                $record,
                                Employee::query()->findOrFail($data['employee_id']),
                                auth()->user(),
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم تُربط العملية')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('تم ربط العملية بالموظف')->body('الإضافة بانتظار الاعتماد في إضافة النقاط.')->success()->send();
                    }),
                Action::make('reject')
                    ->label('رفض')
                    ->modalSubmitActionLabel('رفض')
                    ->color('danger')
                    ->visible(fn (PointsUnmatched $record): bool => $record->status === PointsUnmatched::STATUS_OPEN && self::canManage())
                    ->schema([
                        Textarea::make('reason')->label('سبب الرفض')->required()->maxLength(500),
                    ])
                    ->action(function (PointsUnmatched $record, array $data): void {
                        try {
                            app(TireReturnPoints::class)->reject($record, auth()->user(), $data['reason']);
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم تُرفض العملية')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('تم رفض العملية')->success()->send();
                    }),
            ])
            ->emptyStateHeading('لا توجد عمليات غير مطابقة');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManagePointsUnmatched::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return self::canManage();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    private static function canManage(): bool
    {
        return (auth()->user()?->can('points.manage') ?? false) || (auth()->user()?->can('points.approve') ?? false);
    }
}
