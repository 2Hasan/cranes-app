<?php

namespace App\Filament\Resources\DayStaff;

use App\Enums\AdminNavigation;
use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Filament\Resources\DayStaff\Pages\ManageDayStaff;
use App\Models\DayAttendance;
use App\Models\DaySchedule;
use App\Models\Employee;
use App\Models\WorkGroup;
use App\Services\AuditLogger;
use App\Services\EmployeeService;
use App\Services\WorkTypeMover;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Day staff: fixed daytime schedule, separate from the shift groups. Never added to a group automatically.
 */
class DayStaffResource extends Resource
{
    protected static ?string $model = Employee::class;

    protected static ?string $modelLabel = 'موظف نهاري';

    protected static ?string $pluralModelLabel = 'موظفو النهار الثابت';

    protected static ?string $navigationLabel = 'موظفو النهار الثابت';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSun;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::People;

    protected static ?int $navigationSort = 2;

    /** Weekday numbers as Carbon reports them (0 = Sunday). */
    public const WEEKDAYS = [
        0 => 'الأحد',
        1 => 'الاثنين',
        2 => 'الثلاثاء',
        3 => 'الأربعاء',
        4 => 'الخميس',
        5 => 'الجمعة',
        6 => 'السبت',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('employee_number')->label('الرقم الوظيفي')->required()->maxLength(40)
                ->unique(table: Employee::class, column: 'employee_number', ignoreRecord: true),
            TextInput::make('full_name')->label('الاسم الكامل')->required()->maxLength(160),
            TextInput::make('job_title')->label('المسمى الوظيفي')->maxLength(120),
            TextInput::make('phone')->label('رقم الهاتف')->tel()->maxLength(30),
            Select::make('status')->label('الحالة')->options(EmployeeStatus::class)->default(EmployeeStatus::Active)->required(),
            DatePicker::make('start_date')->label('تاريخ المباشرة')->native(false),
            TextInput::make('starts_at')->label('بداية الدوام')->type('time')->required(),
            TextInput::make('ends_at')->label('نهاية الدوام')->type('time')->required(),
            CheckboxList::make('working_weekdays')->label('أيام العمل')->options(self::WEEKDAYS)->columns(4)->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->query(Employee::query()->day()->with('daySchedule'))
            ->defaultSort('full_name')
            ->searchable()
            ->columns([
                TextColumn::make('full_name')->label('الاسم')->weight('semibold')->searchable(),
                TextColumn::make('employee_number')->label('الرقم الوظيفي')->color('gray'),
                TextColumn::make('phone')->label('الهاتف')->color('gray')->placeholder('—'),
                TextColumn::make('schedule')
                    ->label('الدوام')
                    ->state(fn (Employee $record): string => $record->daySchedule
                        ? substr((string) $record->daySchedule->starts_at, 0, 5).' - '.substr((string) $record->daySchedule->ends_at, 0, 5)
                        : 'غير محدد'),
                TextColumn::make('status')->label('الحالة')->badge(),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('تعديل')
                    ->visible(fn (): bool => auth()->user()?->can('employees.manage') ?? false)
                    ->fillForm(fn (Employee $record): array => [
                        ...$record->only(['employee_number', 'full_name', 'job_title', 'phone', 'status', 'start_date']),
                        'starts_at' => $record->daySchedule?->starts_at,
                        'ends_at' => $record->daySchedule?->ends_at,
                        'working_weekdays' => $record->daySchedule?->working_weekdays ?? [],
                    ])
                    ->using(fn (Employee $record, array $data): Employee => self::save($record, $data)),
                Action::make('attendance')
                    ->label('تسجيل حضور')
                    ->visible(fn (): bool => auth()->user()?->can('employees.manage') ?? false)
                    ->schema([
                        DatePicker::make('attendance_date')->label('التاريخ')->native(false)->default(now())->required(),
                        Toggle::make('present')->label('حاضر')->default(true),
                        TextInput::make('note')->label('ملاحظة')->maxLength(500),
                    ])
                    ->action(function (Employee $record, array $data): void {
                        DayAttendance::query()->updateOrCreate(
                            ['employee_id' => $record->getKey(), 'attendance_date' => CarbonImmutable::parse($data['attendance_date'])->toDateString()],
                            ['present' => (bool) $data['present'], 'note' => $data['note'] ?? null, 'recorded_by' => auth()->id()],
                        );

                        Notification::make()->title('تم تسجيل الحضور')->success()->send();
                    }),
                Action::make('moveToShift')
                    ->label('نقل إلى النوبات')
                    ->color('gray')
                    ->visible(fn (): bool => auth()->user()?->can('employees.manage') ?? false)
                    ->schema([
                        DatePicker::make('effective_on')->label('يسري من تاريخ')->native(false)->default(now())->required(),
                        Select::make('work_group_id')
                            ->label('المجموعة (اختياري)')
                            ->options(fn (): array => WorkGroup::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable()
                            ->helperText('يمكن تعيينه لاحقاً من شاشة المجموعات.'),
                        Textarea::make('reason')->label('سبب النقل')->required()->maxLength(500),
                    ])
                    ->action(function (Employee $record, array $data): void {
                        try {
                            app(WorkTypeMover::class)->toShift(
                                $record,
                                CarbonImmutable::parse($data['effective_on']),
                                filled($data['work_group_id'] ?? null) ? WorkGroup::query()->find($data['work_group_id']) : null,
                                $data['reason'],
                                auth()->user(),
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُنقل الموظف')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

                            return;
                        }

                        Notification::make()->title('تم نقل الموظف إلى النوبات')->success()->send();
                    }),
                Action::make('deleteStaff')
                    ->label('حذف')
                    ->color('danger')
                    ->visible(fn (): bool => auth()->user()?->can('employees.manage') ?? false)
                    ->requiresConfirmation()
                    ->modalDescription('يُخفى الموظف من القوائم والجداول، ويبقى سجله (الحضور والإجازات والنقاط) للمراجعة.')
                    ->schema([
                        Textarea::make('reason')->label('سبب الحذف')->required()->maxLength(500),
                    ])
                    ->action(function (Employee $record, array $data): void {
                        try {
                            app(EmployeeService::class)->delete($record, $data['reason']);
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُحذف الموظف')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

                            return;
                        }

                        Notification::make()->title('تم حذف الموظف')->success()->send();
                    }),
            ])
            ->emptyStateHeading('لا يوجد موظفو نهار ثابت');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function save(?Employee $employee, array $data): Employee
    {
        return DB::transaction(function () use ($employee, $data): Employee {
            $attributes = [
                'employee_number' => $data['employee_number'],
                'full_name' => $data['full_name'],
                'job_title' => $data['job_title'] ?? null,
                'phone' => $data['phone'] ?? null,
                'status' => $data['status'],
                'start_date' => $data['start_date'] ?? null,
                'work_type' => WorkType::Day,
            ];

            $before = $employee?->only(array_keys($attributes));

            if ($employee === null) {
                $employee = Employee::query()->create($attributes);
            } else {
                $employee->update($attributes);
            }

            DaySchedule::query()->updateOrCreate(
                ['employee_id' => $employee->getKey()],
                [
                    'starts_at' => $data['starts_at'],
                    'ends_at' => $data['ends_at'],
                    'working_weekdays' => array_map('intval', $data['working_weekdays'] ?? []),
                ],
            );

            app(AuditLogger::class)->record(
                action: $before === null ? 'day_staff.create' : 'day_staff.update',
                subject: $employee,
                before: $before,
                after: $employee->only(array_keys($attributes)),
            );

            return $employee;
        });
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageDayStaff::route('/'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('employees.view') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('employees.manage') ?? false;
    }
}
