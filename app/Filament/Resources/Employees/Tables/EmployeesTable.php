<?php

namespace App\Filament\Resources\Employees\Tables;

use App\Enums\EmployeeStatus;
use App\Filament\Resources\Employees\Schemas\EmployeeForm;
use App\Models\CallSign;
use App\Models\CallSignUsage;
use App\Models\Employee;
use App\Models\EmployeeCallSignPin;
use App\Models\PatternVersion;
use App\Models\WorkGroup;
use App\Services\CallSigns;
use App\Services\PatternAssignments;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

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
                Action::make('personalPattern')
                    ->label('نمط خاص')
                    ->visible(fn (): bool => auth()->user()?->can('patterns.manage') ?? false)
                    ->schema([
                        Select::make('pattern_version_id')
                            ->label('النمط')
                            ->options(fn (): array => PatternVersion::query()
                                ->with('pattern')
                                ->orderByDesc('version_no')
                                ->get()
                                ->mapWithKeys(fn (PatternVersion $version): array => [
                                    $version->getKey() => $version->pattern->name.' (الإصدار '.$version->version_no.')',
                                ])
                                ->all())
                            ->required()
                            ->searchable(),
                        DatePicker::make('anchor_date')->label('تاريخ بداية الدورة')->native(false)->required(),
                        DatePicker::make('starts_on')->label('يسري من تاريخ')->native(false)->required(),
                        TextInput::make('reason')->label('السبب')->required()->maxLength(500),
                    ])
                    ->action(function (Employee $record, array $data): void {
                        try {
                            app(PatternAssignments::class)->assignEmployee(
                                $record,
                                PatternVersion::query()->findOrFail($data['pattern_version_id']),
                                CarbonImmutable::parse($data['anchor_date']),
                                CarbonImmutable::parse($data['starts_on']),
                                $data['reason'],
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()->title('لم يُحفظ النمط الخاص')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

                            return;
                        }

                        Notification::make()->title('تم تعيين النمط الخاص')->success()->send();
                    }),
                Action::make('callSignPin')
                    ->label('تثبيت نداء')
                    ->visible(fn (): bool => auth()->user()?->can('callsigns.manage') ?? false)
                    ->schema([
                        Select::make('call_sign_id')
                            ->label('النداء')
                            ->options(fn (): array => CallSign::query()->where('is_active', true)->orderBy('sort_order')->pluck('code', 'id')->all())
                            ->required(),
                        Toggle::make('enabled')->label('التثبيت مفعّل')->default(true),
                    ])
                    ->action(function (Employee $record, array $data): void {
                        EmployeeCallSignPin::query()->updateOrCreate(
                            ['employee_id' => $record->getKey()],
                            ['call_sign_id' => $data['call_sign_id'], 'enabled' => (bool) $data['enabled']],
                        );

                        Notification::make()->title('تم حفظ تثبيت النداء')->success()->send();
                    }),
                Action::make('callSignHistory')
                    ->label('سجل النداءات')
                    ->visible(fn (): bool => auth()->user()?->can('callsigns.manage') ?? false)
                    ->action(function (Employee $record): void {
                        $rows = app(CallSigns::class)->history($record->getKey())->take(20);

                        $body = $rows->isEmpty()
                            ? 'لا يوجد سجل نداءات معتمد لهذا الموظف.'
                            : $rows->map(fn (CallSignUsage $usage): string => $usage->work_date->format('Y-m-d').' — '.($usage->callSign?->code ?? '—'))->implode("\n");

                        Notification::make()->title('سجل النداءات (آخر 20)')->body($body)->persistent()->send();
                    }),
            ])
            ->emptyStateHeading('لا يوجد موظفو نوبات')
            ->emptyStateDescription('أضف موظفاً جديداً أو استورد القائمة من Excel.');
    }
}
