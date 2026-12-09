<?php

namespace App\Filament\Resources\CoverAssignments;

use App\Enums\AdminNavigation;
use App\Filament\Resources\CoverAssignments\Pages\ManageCoverAssignments;
use App\Models\CoverAssignment;
use App\Models\Employee;
use App\Models\ShiftType;
use App\Models\WorkGroup;
use App\Services\CoverService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The cover and overtime register. Requests are approved by a supervisor; approval puts the cover on the roster.
 */
class CoverAssignmentResource extends Resource
{
    protected static ?string $model = CoverAssignment::class;

    protected static ?string $modelLabel = 'تكليف تغطية';

    protected static ?string $pluralModelLabel = 'سجل التغطية والعمل الإضافي';

    protected static ?string $navigationLabel = 'التغطية والعمل الإضافي';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Rosters;

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            CoverAssignment::STATUS_REQUESTED => 'مطلوب',
            CoverAssignment::STATUS_APPROVED => 'معتمد',
            CoverAssignment::STATUS_REJECTED => 'مرفوض',
            default => $status,
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->query(CoverAssignment::query()->with(['employee', 'group', 'shiftType'])->latest('work_date'))
            ->columns([
                TextColumn::make('employee.full_name')->label('الموظف')->searchable(),
                TextColumn::make('group.name')->label('المجموعة'),
                TextColumn::make('shiftType.name')->label('النوبة'),
                TextColumn::make('work_date')->label('التاريخ')->date('Y-m-d')->sortable(),
                TextColumn::make('hours')->label('الساعات')->numeric(decimalPlaces: 2),
                TextColumn::make('reason')->label('السبب')->wrap(),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::statusLabel($state)),
            ])
            ->headerActions([
                Action::make('request')
                    ->label('طلب تغطية')
                    ->visible(fn (): bool => auth()->user()?->can('cover.manage') ?? false)
                    ->schema([
                        Select::make('employee_id')
                            ->label('الموظف (نهاري ثابت)')
                            ->options(fn (): array => Employee::query()->day()->orderBy('full_name')->pluck('full_name', 'id')->all())
                            ->searchable()
                            ->required(),
                        Select::make('work_group_id')
                            ->label('المجموعة')
                            ->options(fn (): array => WorkGroup::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                            ->required(),
                        Select::make('shift_type_id')
                            ->label('النوبة')
                            ->options(fn (): array => ShiftType::query()->where('is_active', true)->orderBy('starts_at')->pluck('name', 'id')->all())
                            ->required(),
                        DatePicker::make('work_date')->label('التاريخ')->native(false)->required(),
                        Textarea::make('reason')->label('سبب التكليف')->required()->maxLength(500),
                    ])
                    ->action(function (array $data): void {
                        try {
                            app(CoverService::class)->request(
                                Employee::query()->findOrFail($data['employee_id']),
                                WorkGroup::query()->findOrFail($data['work_group_id']),
                                ShiftType::query()->findOrFail($data['shift_type_id']),
                                CarbonImmutable::parse($data['work_date']),
                                $data['reason'],
                                auth()->user(),
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُسجَّل التكليف')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('تم تسجيل طلب التغطية')->success()->send();
                    }),
                Action::make('suggest')
                    ->label('مقترحون للتغطية')
                    ->color('gray')
                    ->visible(fn (): bool => auth()->user()?->can('cover.manage') ?? false)
                    ->schema([
                        Select::make('work_group_id')
                            ->label('المجموعة')
                            ->options(fn (): array => WorkGroup::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                            ->required(),
                        Select::make('shift_type_id')
                            ->label('النوبة')
                            ->options(fn (): array => ShiftType::query()->where('is_active', true)->orderBy('starts_at')->pluck('name', 'id')->all())
                            ->required(),
                        DatePicker::make('work_date')->label('التاريخ')->native(false)->required(),
                    ])
                    ->action(function (array $data): void {
                        $suggestions = app(CoverService::class)->suggestions(
                            WorkGroup::query()->findOrFail($data['work_group_id']),
                            ShiftType::query()->findOrFail($data['shift_type_id']),
                            CarbonImmutable::parse($data['work_date']),
                        );

                        $body = $suggestions->isEmpty()
                            ? 'لا يوجد موظف نهاري متاح بلا تعارض في هذا الوقت.'
                            : $suggestions->map(fn (array $row): string => $row['employee']->full_name
                                .' — تغطيات هذا الشهر: '.$row['count'].'، ساعات: '.number_format($row['hours'], 2))->implode("\n");

                        Notification::make()->title('المقترحون للتغطية (الأقل تكليفاً أولاً)')->body($body)->persistent()->send();
                    }),
                Action::make('totals')
                    ->label('إجمالي الشهر')
                    ->color('gray')
                    ->visible(fn (): bool => auth()->user()?->can('cover.manage') ?? false)
                    ->action(function (): void {
                        $totals = app(CoverService::class)->monthlyTotals(now()->toImmutable());

                        $body = $totals->isEmpty()
                            ? 'لا توجد تغطيات معتمدة هذا الشهر.'
                            : $totals->map(fn (CoverAssignment $row): string => ($row->employee?->full_name ?? '—')
                                .' — مرات الاستدعاء: '.$row->call_outs.'، ساعات: '.number_format((float) $row->hours, 2))->implode("\n");

                        Notification::make()->title('إجمالي التغطية هذا الشهر')->body($body)->persistent()->send();
                    }),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('اعتماد')
                    ->color('success')
                    ->visible(fn (CoverAssignment $record): bool => $record->status === CoverAssignment::STATUS_REQUESTED
                        && (auth()->user()?->can('cover.manage') ?? false))
                    ->requiresConfirmation()
                    ->action(function (CoverAssignment $record): void {
                        try {
                            app(CoverService::class)->approve($record, auth()->user());
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُعتمد التكليف')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('تم اعتماد التغطية وإضافتها إلى الجدول')->success()->send();
                    }),
                Action::make('reject')
                    ->label('رفض')
                    ->color('danger')
                    ->visible(fn (CoverAssignment $record): bool => $record->status === CoverAssignment::STATUS_REQUESTED
                        && (auth()->user()?->can('cover.manage') ?? false))
                    ->schema([
                        Textarea::make('reason')->label('سبب الرفض')->required()->maxLength(500),
                    ])
                    ->action(function (CoverAssignment $record, array $data): void {
                        app(CoverService::class)->reject($record, auth()->user(), $data['reason']);

                        Notification::make()->title('تم رفض التكليف')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCoverAssignments::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('cover.manage') ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
