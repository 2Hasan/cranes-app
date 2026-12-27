<?php

namespace App\Filament\Resources\CoverAssignments;

use App\Enums\AdminNavigation;
use App\Enums\EmployeeStatus;
use App\Exports\TabularExport;
use App\Filament\Resources\CoverAssignments\Pages\ManageCoverAssignments;
use App\Models\CoverAssignment;
use App\Models\Employee;
use App\Models\ShiftType;
use App\Models\WorkGroup;
use App\Services\CoverReport;
use App\Services\CoverService;
use App\Services\TabularReportPdf;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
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
                TextColumn::make('work_date')->label('التاريخ')->date('j/n/Y')->sortable(),
                TextColumn::make('hours')->label('الساعات')->numeric(decimalPlaces: 2),
                TextColumn::make('reason')->label('السبب')->wrap(),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::statusLabel($state)),
            ])
            ->headerActions([
                ...self::reportActions(),
                Action::make('request')
                    ->label('طلب تغطية')
                    ->modalSubmitActionLabel('إرسال الطلب')
                    ->visible(fn (): bool => auth()->user()?->can('cover.manage') ?? false)
                    ->schema([
                        Select::make('employee_id')
                            ->label('الموظف')
                            ->options(fn (): array => self::employeeOptions())
                            ->searchable()
                            ->live()
                            ->required(),
                        Select::make('work_group_id')
                            ->label('المجموعة')
                            ->options(fn (): array => WorkGroup::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                            ->required(),
                        Select::make('shift_type_id')
                            ->label('النوبة')
                            ->options(fn (): array => ShiftType::query()->where('is_active', true)->orderBy('starts_at')->pluck('name', 'id')->all())
                            ->live()
                            ->required(),
                        DatePicker::make('work_date')->label('التاريخ')->native(false)->live()->required(),
                        Textarea::make('reason')->label('سبب التكليف')->required()->maxLength(500),
                        Placeholder::make('base_conflict')
                            ->label('تعارض مع الدوام الأساسي')
                            ->content(fn (Get $get): string => implode(' ', self::baseConflictsFor($get)).' هل تريد التكليف رغم ذلك؟')
                            ->visible(fn (Get $get): bool => self::baseConflictsFor($get) !== []),
                        Toggle::make('over_base_schedule')
                            ->label('أؤكد التكليف رغم التعارض مع دوامه الأساسي')
                            ->default(false)
                            ->visible(fn (Get $get): bool => self::baseConflictsFor($get) !== []),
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
                                (bool) ($data['over_base_schedule'] ?? false),
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُسجَّل التكليف')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('تم تسجيل طلب التغطية')->success()->send();
                    }),
                Action::make('suggest')
                    ->label('مقترحون للتغطية')
                    ->modalSubmitActionLabel('عرض المقترحين')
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
                            ? 'لا يوجد موظف متاح بلا تعارض في هذا الوقت.'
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
                    ->modalSubmitActionLabel('رفض')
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
                Action::make('delete')
                    ->label('حذف')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (): bool => auth()->user()?->can('cover.manage') ?? false)
                    ->requiresConfirmation()
                    ->modalHeading(fn (CoverAssignment $record): string => 'حذف تغطية '.$record->employee->full_name)
                    ->modalDescription(fn (CoverAssignment $record): string => $record->status === CoverAssignment::STATUS_APPROVED
                        ? 'تُحذف التغطية من السجل ومن الجدول ومن حساب العمل الإضافي، ولا يمكن التراجع.'
                        : 'يُحذف الطلب من السجل، ولا يمكن التراجع.')
                    ->modalSubmitActionLabel('حذف')
                    ->action(function (CoverAssignment $record): void {
                        app(CoverService::class)->delete($record, auth()->user());

                        Notification::make()->title('حُذفت التغطية')->success()->send();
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

    /**
     * The cover and overtime report for every employee, as a PDF and as Excel, for a chosen period (this month by default).
     *
     * @return list<Action>
     */
    private static function reportActions(): array
    {
        $period = fn (): array => [
            DatePicker::make('from')->label('من')->native(false)->default(now()->startOfMonth()->toDateString())->required(),
            DatePicker::make('to')->label('إلى')->native(false)->default(now()->endOfMonth()->toDateString())->required(),
        ];

        return [
            Action::make('reportPdf')
                ->label('تقرير التغطية PDF')
                ->modalSubmitActionLabel('تنزيل التقرير')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('cover.manage') ?? false)
                ->schema($period())
                ->action(function (array $data) {
                    $from = CarbonImmutable::parse($data['from']);
                    $to = CarbonImmutable::parse($data['to']);
                    $report = app(CoverReport::class)->build($from, $to);

                    $pdf = app(TabularReportPdf::class)->render(
                        'تقرير التغطية والعمل الإضافي',
                        'من '.$from->format('j/n/Y').' إلى '.$to->format('j/n/Y'),
                        $report['headings'],
                        $report['rows'],
                    );

                    return response()->streamDownload(function () use ($pdf): void {
                        echo $pdf;
                    }, 'cover-report-'.$from->format('Y-m-d').'.pdf', ['Content-Type' => 'application/pdf']);
                }),
            Action::make('reportExcel')
                ->label('تقرير التغطية Excel')
                ->modalSubmitActionLabel('تنزيل التقرير')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('cover.manage') ?? false)
                ->schema($period())
                ->action(function (array $data) {
                    $report = app(CoverReport::class)->build(CarbonImmutable::parse($data['from']), CarbonImmutable::parse($data['to']));

                    return Excel::download(new TabularExport($report['headings'], $report['rows']), 'cover-report.xlsx');
                }),
        ];
    }

    /** Every active employee, labelled with their work type so the supervisor sees which kind they are. */
    private static function employeeOptions(): array
    {
        return Employee::query()
            ->where('status', EmployeeStatus::Active)
            ->orderBy('full_name')
            ->get()
            ->mapWithKeys(fn (Employee $employee): array => [
                $employee->getKey() => $employee->full_name.' ('.$employee->work_type->getLabel().')',
            ])
            ->all();
    }

    /**
     * The clashes with the employee's own shift for the chosen employee, shift and date, so the form can ask for confirmation.
     *
     * @return list<string>
     */
    private static function baseConflictsFor(Get $get): array
    {
        $employee = filled($get('employee_id')) ? Employee::query()->find($get('employee_id')) : null;
        $shift = filled($get('shift_type_id')) ? ShiftType::query()->find($get('shift_type_id')) : null;
        $date = $get('work_date');

        if ($employee === null || $shift === null || blank($date)) {
            return [];
        }

        return app(CoverService::class)->baseScheduleConflicts($employee, $shift, CarbonImmutable::parse($date));
    }
}
