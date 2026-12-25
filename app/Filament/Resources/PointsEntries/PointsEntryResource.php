<?php

namespace App\Filament\Resources\PointsEntries;

use App\Enums\AdminNavigation;
use App\Filament\Resources\PointsEntries\Pages\ManagePointsEntries;
use App\Models\Employee;
use App\Models\PointsLedgerEntry;
use App\Models\PointsTask;
use App\Services\PointsService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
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
 * Points entries: earnings waiting for approval, manual entries, and the ledger.
 */
class PointsEntryResource extends Resource
{
    protected static ?string $model = PointsLedgerEntry::class;

    protected static ?string $slug = 'points-entries';

    protected static ?string $modelLabel = 'إضافة نقاط';

    protected static ?string $pluralModelLabel = 'إضافة النقاط';

    protected static ?string $navigationLabel = 'إضافة النقاط';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedListBullet;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Points;

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->query(PointsLedgerEntry::query()->with(['employee', 'task'])->latest('id'))
            ->columns([
                TextColumn::make('employee.full_name')->label('الموظف')->searchable(),
                TextColumn::make('task.name')->label('المهمة')->placeholder('—'),
                TextColumn::make('points')->label('النقاط')->numeric(),
                TextColumn::make('operation_date')->label('التاريخ')->date('j/n/Y'),
                TextColumn::make('reference')->label('المرجع')->placeholder('—'),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        PointsLedgerEntry::STATUS_PENDING => 'بانتظار الاعتماد',
                        PointsLedgerEntry::STATUS_APPROVED => 'معتمد',
                        PointsLedgerEntry::STATUS_REJECTED => 'مرفوض',
                        default => $state,
                    }),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->options([
                        PointsLedgerEntry::STATUS_PENDING => 'بانتظار الاعتماد',
                        PointsLedgerEntry::STATUS_APPROVED => 'معتمد',
                        PointsLedgerEntry::STATUS_REJECTED => 'مرفوض',
                    ]),
            ])
            ->headerActions([
                Action::make('manual')
                    ->label('إضافة نقاط يدوياً')
                    ->visible(fn (): bool => auth()->user()?->can('points.manage') ?? false)
                    ->schema([
                        Select::make('points_task_id')
                            ->label('المهمة')
                            ->options(fn (): array => PointsTask::query()->where('is_active', true)->where('source', 'manual')->pluck('name', 'id')->all())
                            ->required(),
                        Select::make('employee_ids')
                            ->label('الموظفون')
                            ->multiple()
                            ->options(fn (): array => Employee::query()->orderBy('full_name')->pluck('full_name', 'id')->all())
                            ->searchable()
                            ->required(),
                        DatePicker::make('operation_date')->label('تاريخ التنفيذ')->native(false)->default(now())->required(),
                        Textarea::make('note')->label('ملاحظة')->maxLength(500),
                    ])
                    ->action(function (array $data): void {
                        $employees = Employee::query()->whereIn('id', $data['employee_ids'])->get()->all();

                        app(PointsService::class)->manual(
                            $employees,
                            PointsTask::query()->findOrFail($data['points_task_id']),
                            CarbonImmutable::parse($data['operation_date']),
                            $data['note'] ?? null,
                            auth()->user(),
                        );

                        Notification::make()->title('أُضيفت النقاط وهي بانتظار الاعتماد')->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('اعتماد')
                    ->color('success')
                    ->visible(fn (PointsLedgerEntry $record): bool => $record->status === PointsLedgerEntry::STATUS_PENDING
                        && (auth()->user()?->can('points.approve') ?? false))
                    ->action(function (PointsLedgerEntry $record): void {
                        app(PointsService::class)->approve($record, auth()->user());

                        Notification::make()->title('تم اعتماد النقاط')->success()->send();
                    }),
                Action::make('reject')
                    ->label('رفض')
                    ->modalSubmitActionLabel('رفض')
                    ->color('danger')
                    ->visible(fn (PointsLedgerEntry $record): bool => $record->status === PointsLedgerEntry::STATUS_PENDING
                        && (auth()->user()?->can('points.approve') ?? false))
                    ->schema([
                        Textarea::make('reason')->label('سبب الرفض')->required()->maxLength(500),
                    ])
                    ->action(function (PointsLedgerEntry $record, array $data): void {
                        try {
                            app(PointsService::class)->reject($record, auth()->user(), $data['reason']);
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم تُرفض الإضافة')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

                            return;
                        }

                        Notification::make()->title('تم رفض الإضافة')->success()->send();
                    }),
                ActionGroup::make([
                    Action::make('editEntry')
                        ->label('تعديل')
                        ->color('gray')
                        ->visible(fn (PointsLedgerEntry $record): bool => $record->kind === PointsLedgerEntry::KIND_EARN
                            && str_starts_with((string) $record->idempotency_key, 'manual:')
                            && $record->status !== PointsLedgerEntry::STATUS_REJECTED
                            && ! PointsLedgerEntry::query()->where('idempotency_key', 'reverse:'.$record->idempotency_key)->exists()
                            && (auth()->user()?->can('points.manage') ?? false))
                        ->fillForm(fn (PointsLedgerEntry $record): array => [
                            'points_task_id' => $record->points_task_id,
                            'operation_date' => $record->operation_date->toDateString(),
                            'note' => $record->note,
                        ])
                        ->schema([
                            Select::make('points_task_id')
                                ->label('المهمة')
                                ->options(fn (): array => PointsTask::query()->where('is_active', true)->where('source', 'manual')->pluck('name', 'id')->all())
                                ->required(),
                            DatePicker::make('operation_date')->label('تاريخ التنفيذ')->native(false)->required(),
                            Textarea::make('note')->label('ملاحظة')->maxLength(500),
                        ])
                        ->requiresConfirmation()
                        ->modalDescription('تُلغى الإضافة السابقة بإضافة عكسية (أو تُرفض إن كانت معلقة)، وتُنشأ إضافة جديدة بانتظار الاعتماد.')
                        ->action(function (PointsLedgerEntry $record, array $data): void {
                            try {
                                app(PointsService::class)->correctManual(
                                    $record,
                                    PointsTask::query()->findOrFail($data['points_task_id']),
                                    CarbonImmutable::parse($data['operation_date']),
                                    $data['note'] ?? null,
                                    auth()->user(),
                                );
                            } catch (ValidationException $exception) {
                                Notification::make()->title('لم تُعدَّل الإضافة')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

                                return;
                            }

                            Notification::make()->title('تم تعديل الإضافة، والجديدة بانتظار الاعتماد')->success()->send();
                        }),
                    Action::make('deleteEntry')
                        ->label('حذف')
                        ->color('danger')
                        ->visible(fn (PointsLedgerEntry $record): bool => $record->kind === PointsLedgerEntry::KIND_EARN
                            && $record->status !== PointsLedgerEntry::STATUS_REJECTED
                            && ! PointsLedgerEntry::query()->where('idempotency_key', 'reverse:'.$record->idempotency_key)->exists()
                            && (auth()->user()?->can('points.approve') ?? false))
                        ->requiresConfirmation()
                        ->modalDescription('الإضافة تبقى في السجل ويُلغى أثرها بإضافة عكسية. الإضافة المعلّقة تُرفض مباشرة.')
                        ->schema([
                            Textarea::make('reason')->label('سبب الحذف')->required()->maxLength(500),
                        ])
                        ->action(function (PointsLedgerEntry $record, array $data): void {
                            $wasPending = $record->status === PointsLedgerEntry::STATUS_PENDING;

                            $reversal = app(PointsService::class)->reverseEarn($record->idempotency_key, auth()->user(), $data['reason']);

                            if (! $wasPending && $reversal === null) {
                                Notification::make()->title('هذه الإضافة عُكست من قبل')->warning()->send();

                                return;
                            }

                            Notification::make()->title($wasPending ? 'تم رفض الإضافة المعلّقة' : 'تم حذف الإضافة بإضافة عكسية')->success()->send();
                        }),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManagePointsEntries::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return (auth()->user()?->can('points.manage') ?? false) || (auth()->user()?->can('points.approve') ?? false);
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
