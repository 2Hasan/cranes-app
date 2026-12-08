<?php

namespace App\Filament\Resources\Employees\Tables;

use App\Enums\EmployeeStatus;
use App\Filament\Resources\Employees\Schemas\EmployeeForm;
use App\Models\Employee;
use App\Models\WorkGroup;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class EmployeesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->query(Employee::query()->with(['department', 'section', 'groupAssignments.group']))
            ->defaultSort('employee_number')
            ->searchable()
            ->columns([
                Split::make([
                    Stack::make([
                        TextColumn::make('full_name')
                            ->label('الاسم')
                            ->weight('semibold')
                            ->searchable(),
                        TextColumn::make('employee_number')
                            ->label('الرقم الوظيفي')
                            ->size('sm')
                            ->color('gray')
                            ->searchable(),
                        TextColumn::make('job_title')
                            ->label('المسمى الوظيفي')
                            ->size('sm')
                            ->color('gray')
                            ->placeholder('—'),
                    ]),
                    Stack::make([
                        TextColumn::make('group')
                            ->label('المجموعة')
                            ->state(fn (Employee $record): ?string => $record->groupOn(now())?->name)
                            ->placeholder('غير معيّن')
                            ->alignEnd(),
                        TextColumn::make('status')
                            ->label('الحالة')
                            ->badge()
                            ->alignEnd(),
                    ]),
                ]),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->options(EmployeeStatus::class),
                SelectFilter::make('group')
                    ->label('المجموعة')
                    ->options(fn (): array => WorkGroup::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('groupAssignments', fn (Builder $assignments) => $assignments
                            ->where('work_group_id', $data['value'])
                            ->whereDate('starts_on', '<=', now()->toDateString())
                            ->where(fn (Builder $open) => $open
                                ->whereNull('ends_on')
                                ->orWhereDate('ends_on', '>=', now()->toDateString())))
                        : $query),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('تعديل')
                    ->visible(fn (): bool => auth()->user()?->can('employees.manage') ?? false)
                    ->using(fn (Employee $record, array $data): Employee => EmployeeForm::save($record, $data)),
            ])
            ->emptyStateHeading('لا يوجد موظفو نوبات')
            ->emptyStateDescription('أضف موظفاً جديداً أو استورد القائمة من Excel.');
    }
}
