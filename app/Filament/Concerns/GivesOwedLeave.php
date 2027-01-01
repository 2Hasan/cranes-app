<?php

namespace App\Filament\Concerns;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\LeaveAvailability;
use App\Services\LeavePriority;
use App\Services\LeaveRequests;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The table beside the date of a roster: who is owed a leave that day, in the order they should get it. Those chosen go
 * on leave at once. Goes with EditsRosterEntries.
 */
trait GivesOwedLeave
{
    public function canGiveOwedLeave(): bool
    {
        return auth()->user()?->can('leave.approve') ?? false;
    }

    public function leavePriorityAction(): Action
    {
        return Action::make('leavePriority')
            ->modalHeading('مستحقو الإجازة')
            ->modalDescription(fn (array $arguments): string => CarbonImmutable::parse($arguments['date'])->locale('ar')->translatedFormat('l j/n/Y'))
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('اعتماد الإجازة')
            ->modalSubmitAction(fn (Action $action, array $arguments): Action|false => $this->owedLeave($arguments)->contains('can_take', true) ? $action : false)
            ->visible(fn (): bool => $this->canGiveOwedLeave())
            ->fillForm(['employees' => []])
            ->schema(fn (array $arguments): array => [
                ViewField::make('employees')
                    ->label('الموظفون')
                    ->hiddenLabel()
                    ->view('filament.rosters.leave-priority')
                    ->viewData(['rows' => $this->owedLeave($arguments)->all()])
                    ->live()
                    ->required()
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($arguments): void {
                        if ($this->chosenForLeave($arguments, $value)->count() !== count((array) $value)) {
                            $fail('تغيّر الجدول أو الرصيد بعد فتح النافذة. أغلقها وافتحها من جديد.');
                        }
                    }),
                Textarea::make('reason')
                    ->label('سبب الاستثناء')
                    ->helperText(fn (Get $get): string => implode(' ', $this->owedLeaveWarnings($arguments, $get('employees'))))
                    ->visible(fn (Get $get): bool => $this->owedLeaveWarnings($arguments, $get('employees')) !== [])
                    ->rows(2)
                    ->required()
                    ->maxLength(500),
            ])
            ->action(function (array $arguments, array $data, Action $action): void {
                $day = CarbonImmutable::parse($arguments['date']);
                $chosen = $this->chosenForLeave($arguments, $data['employees']);

                try {
                    DB::transaction(function () use ($chosen, $day, $data): void {
                        foreach ($chosen as $row) {
                            $request = app(LeaveRequests::class)->submit(
                                Employee::query()->findOrFail($row['employee_id']),
                                LeaveType::query()->findOrFail($row['leave_type_id']),
                                $day,
                                $day,
                                'من جدول مستحقي الإجازة',
                                auth()->user(),
                            );

                            app(LeaveRequests::class)->approve($request, auth()->user(), $data['reason'] ?? null);
                        }
                    });
                } catch (ValidationException $exception) {
                    $this->notifyRefused('لم تُعتمد الإجازة', $exception);

                    $action->halt();

                    return;
                }

                $this->clearSwapFirst();

                Notification::make()
                    ->title('اعتُمدت الإجازة')
                    ->body($chosen->pluck('name')->implode('، ').'. ظهرت في الجدول وخُصم يوم من الرصيد.')
                    ->success()
                    ->send();
            });
    }

    /**
     * @param  array<string, mixed>  $arguments  Those of the window, with its date.
     * @return Collection<int, array<string, mixed>> As LeavePriority gives them.
     */
    private function owedLeave(array $arguments): Collection
    {
        $day = CarbonImmutable::parse($arguments['date']);

        return app(LeavePriority::class)->on($day, $this->versionsOn($day));
    }

    /**
     * The rows of those marked in the window who can go on leave.
     *
     * @param  array<string, mixed>  $arguments
     * @return Collection<int, array<string, mixed>>
     */
    private function chosenForLeave(array $arguments, mixed $employeeIds): Collection
    {
        return $this->owedLeave($arguments)
            ->where('can_take', true)
            ->whereIn('employee_id', array_map(intval(...), (array) $employeeIds))
            ->values();
    }

    /**
     * What stands against those marked going on leave together.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    private function owedLeaveWarnings(array $arguments, mixed $employeeIds): array
    {
        $chosen = Employee::query()->findMany($this->chosenForLeave($arguments, $employeeIds)->pluck('employee_id'));

        return $chosen
            ->map(fn (Employee $employee): LeaveRequest => (new LeaveRequest(['starts_on' => $arguments['date'], 'ends_on' => $arguments['date']]))
                ->setRelation('employee', $employee))
            ->flatMap(fn (LeaveRequest $leave): array => app(LeaveAvailability::class)->warnings($leave, $chosen->modelKeys()))
            ->pluck('message')
            ->unique()
            ->values()
            ->all();
    }
}
