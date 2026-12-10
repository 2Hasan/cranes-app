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
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

class EmployeeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('employee_number')
                ->label('الرقم الوظيفي')
                ->required()
                ->maxLength(40)
                ->unique(table: Employee::class, column: 'employee_number', ignoreRecord: true),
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
