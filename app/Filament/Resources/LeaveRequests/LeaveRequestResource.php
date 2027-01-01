<?php

namespace App\Filament\Resources\LeaveRequests;

use App\Enums\AdminNavigation;
use App\Exports\TabularExport;
use App\Filament\Resources\LeaveRequests\Pages\ManageLeaveRequests;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\ArabicCount;
use App\Services\AuditLogger;
use App\Services\LeaveAvailability;
use App\Services\LeaveLedger;
use App\Services\LeaveReport;
use App\Services\LeaveRequests as LeaveRequestService;
use App\Services\TabularReportPdf;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use UnitEnum;

class LeaveRequestResource extends Resource
{
    protected static ?string $model = LeaveRequest::class;

    protected static ?string $modelLabel = 'طلب إجازة';

    protected static ?string $pluralModelLabel = 'طلبات الإجازات';

    protected static ?string $navigationLabel = 'طلبات الإجازات';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Leave;

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function statusLabel(string $status): string
    {
        return LeaveRequest::statusLabel($status);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->query(LeaveRequest::query()->with(['employee', 'leaveType'])->latest('starts_on'))
            ->columns([
                TextColumn::make('employee.full_name')->label('الموظف')->searchable(),
                TextColumn::make('leaveType.name')->label('النوع'),
                TextColumn::make('starts_on')->label('من')->date('j/n/Y'),
                TextColumn::make('ends_on')->label('إلى')->date('j/n/Y'),
                TextColumn::make('days')
                    ->label('المدة')
                    ->formatStateUsing(fn ($state, LeaveRequest $record): string => LeaveRequest::length((int) $state, $record->hours !== null ? (float) $record->hours : null)),
                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::statusLabel($state))
                    ->color(fn (string $state): string => LeaveRequest::statusColor($state)),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->options(fn (): array => collect([
                        LeaveRequest::STATUS_REQUESTED,
                        LeaveRequest::STATUS_APPROVED,
                        LeaveRequest::STATUS_REJECTED,
                        LeaveRequest::STATUS_CANCELLED,
                        LeaveRequest::STATUS_TAKEN,
                    ])->mapWithKeys(fn (string $status): array => [$status => self::statusLabel($status)])->all())
                    ->default(LeaveRequest::STATUS_REQUESTED),
            ])
            ->headerActions([
                ...self::reportActions(),
                self::addBalanceAction(),
                Action::make('submit')
                    ->label('طلب إجازة')
                    ->modalSubmitActionLabel('إرسال الطلب')
                    ->icon('heroicon-o-plus')
                    ->visible(fn (): bool => auth()->user()?->can('leave.request') ?? false)
                    ->schema([
                        Select::make('employee_id')
                            ->label('الموظف')
                            ->options(fn (): array => Employee::query()->shift()->orderBy('full_name')->pluck('full_name', 'id')->all())
                            ->searchable()
                            ->required(),
                        Select::make('leave_type_id')
                            ->label('نوع الإجازة')
                            ->options(fn (): array => LeaveType::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                            ->live()
                            ->required(),
                        DatePicker::make('starts_on')->label('من')->native(false)->required(),
                        DatePicker::make('ends_on')
                            ->label('إلى')
                            ->native(false)
                            ->visible(fn (Get $get): bool => ! self::isHourly($get('leave_type_id')))
                            ->required(fn (Get $get): bool => ! self::isHourly($get('leave_type_id'))),
                        TextInput::make('hours')
                            ->label('عدد الساعات')
                            ->numeric()
                            ->minValue(0.5)
                            ->maxValue(24)
                            ->step(0.5)
                            ->visible(fn (Get $get): bool => self::isHourly($get('leave_type_id')))
                            ->required(fn (Get $get): bool => self::isHourly($get('leave_type_id'))),
                        Textarea::make('notes')->label('ملاحظات')->maxLength(1000),
                        FileUpload::make('attachments')
                            ->label('مستندات (مثل التقرير الطبي)')
                            ->multiple()
                            ->disk('local')
                            ->directory('leave-attachments')
                            ->visibility('private')
                            ->maxSize(5120),
                    ])
                    ->action(function (array $data): void {
                        $attachments = collect($data['attachments'] ?? [])
                            ->map(fn (string $path): array => ['path' => $path, 'name' => basename($path)])
                            ->values()
                            ->all();

                        try {
                            app(LeaveRequestService::class)->submit(
                                Employee::query()->findOrFail($data['employee_id']),
                                LeaveType::query()->findOrFail($data['leave_type_id']),
                                CarbonImmutable::parse($data['starts_on']),
                                CarbonImmutable::parse($data['ends_on'] ?? $data['starts_on']),
                                $data['notes'] ?? null,
                                auth()->user(),
                                $attachments,
                                isset($data['hours']) ? (float) $data['hours'] : null,
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُقدَّم الطلب')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('تم تقديم الطلب')->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('اعتماد')
                    ->color('success')
                    ->visible(fn (LeaveRequest $record): bool => $record->status === LeaveRequest::STATUS_REQUESTED && self::canDecide($record))
                    ->modalHeading('اعتماد الإجازة')
                    ->modalDescription(fn (LeaveRequest $record): string => self::describe($record))
                    ->modalSubmitActionLabel('اعتماد')
                    ->schema(function (LeaveRequest $record): array {
                        $warnings = app(LeaveAvailability::class)->warnings($record);

                        return $warnings === [] ? [] : [
                            Placeholder::make('warnings')
                                ->label('ما يخالفه هذا الاعتماد')
                                ->content(new HtmlString(collect($warnings)->map(fn (array $warning): string => '<p>'.e($warning['message']).'</p>')->implode(''))),
                            Textarea::make('exception_reason')
                                ->label('سبب الاستثناء')
                                ->required()
                                ->maxLength(500),
                        ];
                    })
                    ->action(function (LeaveRequest $record, array $data): void {
                        try {
                            app(LeaveRequestService::class)->approve($record, auth()->user(), $data['exception_reason'] ?? null);
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُعتمد الطلب')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('تم اعتماد الإجازة')->success()->send();
                    }),
                Action::make('reject')
                    ->label('رفض')
                    ->color('danger')
                    ->visible(fn (LeaveRequest $record): bool => $record->status === LeaveRequest::STATUS_REQUESTED && self::canDecide($record))
                    ->modalHeading('رفض الطلب')
                    ->modalDescription(fn (LeaveRequest $record): string => self::describe($record))
                    ->modalSubmitActionLabel('رفض')
                    ->schema([
                        Textarea::make('reason')->label('سبب الرفض')->required()->maxLength(500),
                    ])
                    ->action(function (LeaveRequest $record, array $data): void {
                        try {
                            app(LeaveRequestService::class)->reject($record, auth()->user(), $data['reason']);
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُرفض الطلب')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('تم رفض الطلب')->success()->send();
                    }),
                ActionGroup::make([
                    Action::make('attachments')
                        ->label('المرفقات')
                        ->color('gray')
                        ->visible(fn (LeaveRequest $record): bool => $record->attachments()->exists()
                            && (auth()->user()?->can('leave.approve') ?? false))
                        ->modalHeading('مرفقات الإجازة')
                        ->modalContent(fn (LeaveRequest $record) => view('filament.leave-requests.attachments', [
                            'attachments' => $record->attachments,
                        ]))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('إغلاق'),
                    Action::make('cancel')
                        ->label('إلغاء')
                        ->modalSubmitActionLabel('إلغاء الإجازة')
                        ->modalCancelActionLabel('رجوع')
                        ->color('gray')
                        ->visible(fn (LeaveRequest $record): bool => in_array($record->status, [LeaveRequest::STATUS_REQUESTED, LeaveRequest::STATUS_APPROVED], true)
                            && (auth()->user()?->can('leave.approve') ?? false))
                        ->schema([
                            Textarea::make('reason')->label('سبب الإلغاء')->required()->maxLength(500),
                        ])
                        ->action(function (LeaveRequest $record, array $data): void {
                            try {
                                app(LeaveRequestService::class)->cancel($record, auth()->user(), $data['reason']);
                            } catch (ValidationException $exception) {
                                Notification::make()->title('لم يُلغَ الطلب')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                                return;
                            }

                            Notification::make()->title('تم إلغاء الطلب')->success()->send();
                        }),
                    Action::make('deleteRequest')
                        ->label('حذف')
                        ->color('danger')
                        ->visible(fn (LeaveRequest $record): bool => in_array($record->status, [LeaveRequest::STATUS_REQUESTED, LeaveRequest::STATUS_REJECTED, LeaveRequest::STATUS_CANCELLED], true)
                            && (auth()->user()?->can('leave.approve') ?? false))
                        ->requiresConfirmation()
                        ->modalDescription('يُحذف الطلب نهائياً. الطلب المعتمد يُلغى بدلاً من حذفه ليبقى أثره في الرصيد.')
                        ->action(function (LeaveRequest $record): void {
                            app(AuditLogger::class)->record(
                                action: 'leave.delete',
                                subject: $record,
                                before: [
                                    'status' => $record->status,
                                    'starts_on' => $record->starts_on->toDateString(),
                                    'ends_on' => $record->ends_on->toDateString(),
                                ],
                            );

                            $record->delete();

                            Notification::make()->title('تم حذف الطلب')->success()->send();
                        }),
                ]),
            ])
            ->emptyStateHeading('لا توجد طلبات إجازات')
            ->emptyStateDescription('الجدول يعرض الطلبات بانتظار الاعتماد افتراضياً. غيّر فلتر الحالة لرؤية الباقي.')
            ->emptyStateIcon(Heroicon::OutlinedInboxArrowDown);
    }

    /** Who the leave is for, its type and its days, for the dialogs that decide on it. */
    private static function describe(LeaveRequest $request): string
    {
        $from = $request->starts_on->format('j/n/Y');
        $to = $request->ends_on->format('j/n/Y');

        return $request->employee->full_name.'، '.$request->leaveType->label().($from === $to ? " يوم {$from}" : " من {$from} إلى {$to}");
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageLeaveRequests::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('leave.approve') ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /** Adds compensatory or extra days to the balance of those chosen, or takes them off to correct a mistake. */
    private static function addBalanceAction(): Action
    {
        return Action::make('addBalance')
            ->label('إضافة رصيد')
            ->icon('heroicon-o-plus-circle')
            ->color('gray')
            ->visible(fn (): bool => auth()->user()?->can('leave.approve') ?? false)
            ->modalHeading('إضافة رصيد إجازات')
            ->modalSubmitActionLabel('حفظ')
            ->schema([
                Select::make('employee_ids')
                    ->label('الموظفون')
                    ->multiple()
                    ->options(fn (): array => Employee::query()->orderBy('full_name')->pluck('full_name', 'id')->all())
                    ->searchable()
                    ->required(),
                ToggleButtons::make('leave_type_id')
                    ->label('نوع الرصيد')
                    ->options(fn (): array => LeaveType::query()->owed()->pluck('name', 'id')->all())
                    ->inline()
                    ->required(),
                ToggleButtons::make('direction')
                    ->label('العملية')
                    ->options(['add' => 'إضافة', 'deduct' => 'خصم'])
                    ->default('add')
                    ->helperText('الخصم لتصحيح رصيد أُضيف بالخطأ.')
                    ->inline()
                    ->required(),
                TextInput::make('days')
                    ->label('عدد الأيام')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(365)
                    ->required(),
                Textarea::make('reason')
                    ->label('السبب')
                    ->helperText('يظهر للموظف في حركات رصيده.')
                    ->rows(2)
                    ->required()
                    ->maxLength(250),
            ])
            ->action(function (array $data): void {
                $isAdded = $data['direction'] === 'add';
                $employees = Employee::query()->findMany($data['employee_ids']);
                $type = LeaveType::query()->owed()->findOrFail($data['leave_type_id']);

                DB::transaction(function () use ($employees, $type, $data, $isAdded): void {
                    foreach ($employees as $employee) {
                        app(LeaveLedger::class)->adjust($employee, $type, $isAdded ? (int) $data['days'] : -(int) $data['days'], $data['reason'], auth()->user());
                    }
                });

                Notification::make()
                    ->title($isAdded ? 'أُضيف الرصيد' : 'خُصم الرصيد')
                    ->body($type->label().'، '.ArabicCount::days((int) $data['days']).': '.$employees->pluck('full_name')->implode('، '))
                    ->success()
                    ->send();
            });
    }

    /**
     * The all-employees leave report as a PDF and as Excel, for a chosen period (the current month by default).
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
                ->label('تقرير الإجازات PDF')
                ->modalSubmitActionLabel('تنزيل التقرير')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('leave.approve') ?? false)
                ->schema($period())
                ->action(function (array $data) {
                    $from = CarbonImmutable::parse($data['from']);
                    $to = CarbonImmutable::parse($data['to']);
                    $report = app(LeaveReport::class)->build($from, $to);

                    $pdf = app(TabularReportPdf::class)->render(
                        'تقرير الإجازات',
                        'من '.$from->format('j/n/Y').' إلى '.$to->format('j/n/Y'),
                        $report['headings'],
                        $report['rows'],
                    );

                    return response()->streamDownload(function () use ($pdf): void {
                        echo $pdf;
                    }, 'leave-report-'.$from->format('Y-m-d').'.pdf', ['Content-Type' => 'application/pdf']);
                }),
            Action::make('reportExcel')
                ->label('تقرير الإجازات Excel')
                ->modalSubmitActionLabel('تنزيل التقرير')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('leave.approve') ?? false)
                ->schema($period())
                ->action(function (array $data) {
                    $report = app(LeaveReport::class)->build(CarbonImmutable::parse($data['from']), CarbonImmutable::parse($data['to']));

                    return Excel::download(new TabularExport($report['headings'], $report['rows']), 'leave-report.xlsx');
                }),
        ];
    }

    private static function canDecide(LeaveRequest $record): bool
    {
        $user = auth()->user();

        return $user !== null && $user->can('leave.approve') && $record->leaveType->canBeDecidedBy($user);
    }

    /** An hourly leave type is one measured in hours; its request has no end date. */
    private static function isHourly(mixed $leaveTypeId): bool
    {
        return $leaveTypeId !== null
            && LeaveType::query()->whereKey($leaveTypeId)->where('unit', 'hours')->exists();
    }
}
