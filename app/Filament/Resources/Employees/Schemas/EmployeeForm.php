<?php

namespace App\Filament\Resources\Employees\Schemas;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Section;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\EmployeeService;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;

class EmployeeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            self::numberInput(),
            TextInput::make('full_name')
                ->label('الاسم الكامل')
                ->required()
                ->maxLength(160),
            TextInput::make('job_title')
                ->label('المسمى الوظيفي')
                ->maxLength(120),
            TextInput::make('phone')
                ->label('رقم الهاتف')
                ->tel()
                ->maxLength(30),
            self::usernameInput(),
            Select::make('department_id')
                ->label('الإدارة')
                ->options(fn (): array => Department::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                ->live()
                ->searchable(),
            Select::make('section_id')
                ->label('القسم')
                ->options(fn (Get $get): array => Section::query()
                    ->where('is_active', true)
                    ->when($get('department_id'), fn ($query, $departmentId) => $query->where('department_id', $departmentId))
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->all())
                ->searchable(),
            Select::make('status')
                ->label('الحالة')
                ->options(EmployeeStatus::class)
                ->default(EmployeeStatus::Active)
                ->required(),
            DatePicker::make('start_date')
                ->label('تاريخ المباشرة')
                ->native(false),
            Select::make('group_id')
                ->label('المجموعة')
                ->options(fn (): array => WorkGroup::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->visible(fn (?Employee $record): bool => $record === null)
                ->helperText('التعيين في المجموعة يبدأ من التاريخ التالي. النقل بين المجموعات يتم من النقل الذكي.'),
            DatePicker::make('group_starts_on')
                ->label('تاريخ بدء التعيين في المجموعة')
                ->native(false)
                ->default(now())
                ->visible(fn (?Employee $record): bool => $record === null),
            Select::make('user_id')
                ->label('الحساب المرتبط')
                ->options(fn (?Employee $record): array => User::query()
                    ->whereNotIn('id', Employee::query()
                        ->whereNotNull('user_id')
                        ->when($record, fn ($query) => $query->whereKeyNot($record->getKey()))
                        ->pluck('user_id'))
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->all())
                ->searchable()
                ->helperText('اختياري. يربط الموظف بحساب دخول النظام.'),
            Textarea::make('notes')
                ->label('ملاحظات')
                ->maxLength(2000)
                ->columnSpanFull(),
        ])->columns(2);
    }

    /**
     * The employee number, for both kinds of staff. A deleted employee keeps theirs: adding it again brings them back,
     * so the window says whose it is, and nobody else can be changed to it.
     */
    public static function numberInput(): TextInput
    {
        $deleted = fn (?string $number): ?Employee => app(EmployeeService::class)->deletedWithNumber($number);

        return TextInput::make('employee_number')
            ->label('الرقم الوظيفي')
            ->required()
            ->maxLength(40)
            ->live(onBlur: true)
            ->unique(
                table: Employee::class,
                column: 'employee_number',
                ignoreRecord: true,
                modifyRuleUsing: fn (Unique $rule): Unique => $rule->withoutTrashed(),
            )
            ->rule(fn (?Employee $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record, $deleted): void {
                $holder = $record === null ? null : $deleted((string) $value);

                if ($holder !== null) {
                    $fail("هذا رقم موظف محذوف: {$holder->full_name}. لإعادته أضفه من جديد بهذا الرقم.");
                }
            })
            ->helperText(function (?string $state, ?Employee $record) use ($deleted): ?string {
                $holder = $record === null ? $deleted($state) : null;

                return $holder === null
                    ? null
                    : "هذا رقم موظف محذوف: {$holder->full_name}. عند الحفظ يعود بسجله السابق (الإجازات والنقاط)، وما تتركه فارغاً يبقى كما كان.";
            });
    }

    /** The username printed on the duties sheet, for both kinds of staff. */
    public static function usernameInput(): TextInput
    {
        return TextInput::make('system_username')
            ->label('اسم المستخدم')
            ->maxLength(60)
            ->extraInputAttributes(['dir' => 'ltr'])
            ->helperText('يظهر في كشف الواجبات، ولا علاقة له بالدخول إلى هذا النظام.');
    }

    /**
     * Runs the save of the window that adds an employee. It says when a deleted one came back, and when the save is
     * refused it stays open with the reason.
     *
     * @param  Closure(): Employee  $save
     */
    public static function add(CreateAction $action, Closure $save): Employee
    {
        try {
            $employee = $save();
        } catch (ValidationException $exception) {
            Notification::make()->title('لم يُضف الموظف')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

            throw new Halt;
        }

        if (! $employee->wasRecentlyCreated) {
            $action->successNotificationTitle('عاد الموظف بسجله السابق');
        }

        return $employee;
    }

    /**
     * Saves the form data through the service, so the change is audited and the group is placed correctly.
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(?Employee $employee, array $data): Employee
    {
        $group = filled($data['group_id'] ?? null) ? WorkGroup::query()->find($data['group_id']) : null;
        $startsOn = filled($data['group_starts_on'] ?? null) ? Carbon::parse($data['group_starts_on']) : null;

        $attributes = Arr::except($data, ['group_id', 'group_starts_on']);

        if ($employee === null) {
            $attributes['work_type'] = WorkType::Shift;
        }

        return app(EmployeeService::class)->save($attributes, $employee, $group, $startsOn);
    }
}
