<?php

namespace App\Filament\Resources\Rosters\Pages;

use App\Exports\RosterExport;
use App\Filament\Resources\Rosters\RosterResource;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Services\LeaveRequests;
use App\Services\RosterApprover;
use App\Services\RosterChecker;
use App\Services\RosterEditor;
use App\Services\RosterGrid;
use App\Services\RosterReportPdf;
use App\Services\RosterSuggester;
use App\Services\RosterVersioner;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The roster page: the grid is shown here, and its cells are edited by a click. A click on a cell opens its menu;
 * the swap mode takes two clicks; a click on a name suggests people to cover that person's shortage.
 */
class ViewRoster extends ViewRecord
{
    protected static string $resource = RosterResource::class;

    protected string $view = 'filament.rosters.view';

    /** Whether the next two cell clicks swap two shifts. */
    public bool $swapMode = false;

    /** The first cell picked in swap mode, waiting for the second. */
    public ?int $swapFirst = null;

    /** 'day' lays one day out as the daily sheet does; 'matrix' shows every employee across the period. */
    public string $gridMode = 'day';

    /** The day the day view shows, as Y-m-d; empty means the first day of the period. */
    public string $dayDate = '';

    public function toggleSwapMode(): void
    {
        $this->swapMode = ! $this->swapMode;
        $this->swapFirst = null;
    }

    public function clickCell(int $entryId): void
    {
        if ($this->getRecord()->latestVersion()?->isApproved()) {
            Notification::make()
                ->title('الجدول معتمد')
                ->body('أنشئ نسخة جديدة من زر «تعديل بنسخة جديدة» لتعديل النوبات.')
                ->warning()
                ->send();

            return;
        }

        if (! $this->swapMode) {
            $this->mountAction('editCell', ['entry' => $entryId]);

            return;
        }

        if ($this->swapFirst === null) {
            $this->swapFirst = $entryId;

            return;
        }

        if ($this->swapFirst === $entryId) {
            $this->swapFirst = null;

            return;
        }

        $first = $this->swapFirst;
        $this->swapFirst = null;
        $this->swapMode = false;

        $this->mountAction('confirmSwap', ['first' => $first, 'second' => $entryId]);
    }

    public function suggestFor(int $employeeId): void
    {
        $this->mountAction('suggestCover', ['employee' => $employeeId]);
    }

    /** @return array{dates: list<string>, rows: list<array<string, mixed>>} */
    public function grid(): array
    {
        $version = $this->getRecord()->latestVersion();

        return $version === null
            ? ['dates' => [], 'rows' => []]
            : app(RosterGrid::class)->interactive($version);
    }

    /** @return array<string, string> */
    public function days(): array
    {
        return $this->dateOptions();
    }

    /** @return array{date: string, group: string, shifts: list<string>, lines: list<list<array<string, mixed>|null>>} */
    public function dayGrid(): array
    {
        $version = $this->getRecord()->latestVersion();
        $day = $this->selectedDay();

        return $version === null
            ? ['date' => $day->toDateString(), 'group' => '', 'shifts' => [], 'lines' => []]
            : app(RosterGrid::class)->day($version, $day);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('findings')
                ->label('المخالفات والنقص')
                ->color('warning')
                ->modalHeading('المخالفات والنقص')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('إغلاق')
                ->modalContent(fn (Roster $record) => view(
                    'filament.rosters.findings',
                    $record->latestVersion() === null
                        ? ['findings' => [], 'understaffed' => []]
                        : app(RosterChecker::class)->check($record->latestVersion()),
                )),
            Action::make('approve')
                ->label('اعتماد الجدول')
                ->color('success')
                ->icon('heroicon-o-check-badge')
                ->visible(fn (Roster $record): bool => (auth()->user()?->can('rosters.approve') ?? false)
                    && $record->latestVersion() !== null
                    && ! $record->latestVersion()->isApproved())
                ->modalDescription(function (Roster $record): ?string {
                    $version = $record->latestVersion();

                    if ($version === null) {
                        return null;
                    }

                    $checked = app(RosterChecker::class)->check($version);

                    $warnings = collect($checked['findings'])->pluck('message')->merge(
                        collect($checked['understaffed'])->map(fn (array $shortage): string => $shortage['date'].': نوبة '.$shortage['shift'].' عددها '.$shortage['count'].' والحد الأدنى '.$shortage['minimum']),
                    )->values();

                    return $warnings->isEmpty()
                        ? 'لا توجد تحذيرات في هذا الجدول.'
                        : 'تحذيرات في الجدول ('.$warnings->count().'): '.$warnings->take(20)->implode(' | ');
                })
                ->schema([
                    Textarea::make('reason')
                        ->label('سبب الاعتماد (مطلوب عند وجود تحذيرات)')
                        ->maxLength(500),
                ])
                ->requiresConfirmation()
                ->action(function (Roster $record, array $data): void {
                    try {
                        app(RosterApprover::class)->approve($record->latestVersion(), auth()->user(), $data['reason'] ?? null);
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم يُعتمد الجدول')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                        return;
                    }

                    Notification::make()->title('تم اعتماد الجدول')->success()->send();
                }),
            Action::make('deleteDraft')
                ->label('حذف المسودة')
                ->color('danger')
                ->visible(fn (Roster $record): bool => (auth()->user()?->can('rosters.manage') ?? false)
                    && $record->latestVersion() !== null
                    && ! $record->latestVersion()->isApproved()
                    && ! $record->versions()->where('status', RosterVersion::STATUS_APPROVED)->exists())
                ->requiresConfirmation()
                ->modalDescription('تُحذف المسودة ونوباتها نهائياً. الجدول الذي اعتُمد من قبل لا يُحذف.')
                ->action(function (Roster $record): void {
                    try {
                        app(RosterVersioner::class)->deleteDraft($record, auth()->user());
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم تُحذف المسودة')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                        return;
                    }

                    Notification::make()->title('تم حذف المسودة')->success()->send();

                    $this->redirect(RosterResource::getUrl('index'));
                }),
            Action::make('newVersion')
                ->label('تعديل بنسخة جديدة')
                ->color('warning')
                ->visible(fn (Roster $record): bool => (auth()->user()?->can('rosters.manage') ?? false)
                    && $record->latestVersion()?->isApproved() === true)
                ->schema([
                    Textarea::make('reason')
                        ->label('سبب التعديل على الجدول المعتمد')
                        ->required()
                        ->maxLength(500),
                ])
                ->action(function (Roster $record, array $data): void {
                    try {
                        app(RosterVersioner::class)->newDraft($record, auth()->user(), $data['reason']);
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم تُنشأ النسخة')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

                        return;
                    }

                    Notification::make()->title('أُنشئت نسخة مسودة جديدة')->success()->send();
                }),
            Action::make('diff')
                ->label('مقارنة بالنسخة السابقة')
                ->color('gray')
                ->visible(fn (Roster $record): bool => $record->versions()->count() >= 2)
                ->modalHeading('الفروق بين النسختين')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('إغلاق')
                ->modalContent(function (Roster $record): View {
                    $newer = $record->latestVersion();
                    $older = $record->versions()->where('version_no', $newer->version_no - 1)->first();

                    $changes = $older === null ? [] : app(RosterVersioner::class)->diff($older, $newer);

                    $labels = ShiftType::query()->pluck('name', 'id')
                        ->mapWithKeys(fn (string $name, int $id): array => ['shift:'.$id => $name])
                        ->merge(['off:off' => 'راحة', 'off:leave' => 'إجازة', 'off:absent' => 'غياب'])
                        ->all();

                    return view('filament.rosters.diff', [
                        'older' => $older,
                        'newer' => $newer,
                        'changes' => $changes,
                        'names' => Employee::query()
                            ->whereIn('id', collect($changes)->pluck('employee_id'))
                            ->pluck('full_name', 'id')
                            ->all(),
                        'labels' => $labels,
                    ]);
                }),
            Action::make('pdf')
                ->label('تصدير PDF')
                ->color('gray')
                ->action(fn (Roster $record) => response()->streamDownload(function () use ($record): void {
                    echo app(RosterReportPdf::class)->render($record->latestVersion());
                }, 'roster-'.$record->getKey().'.pdf', ['Content-Type' => 'application/pdf'])),
            Action::make('excel')
                ->label('تصدير Excel')
                ->color('gray')
                ->action(fn (Roster $record) => Excel::download(
                    new RosterExport($record->latestVersion(), app(RosterGrid::class)),
                    'roster-'.$record->getKey().'.xlsx',
                )),
            // Opened by clicks on the grid, so no header button is shown. A hidden action could not be mounted.
            Action::make('editCell')
                ->extraAttributes(['class' => 'hidden'])
                ->modalHeading('تعديل النوبة')
                ->modalSubmitActionLabel('حفظ')
                ->fillForm(function (array $arguments): array {
                    $entry = RosterEntry::query()->findOrFail($arguments['entry']);

                    return [
                        'action' => 'shift',
                        'shift_type_id' => $entry->shift_type_id,
                        'leave_from' => $entry->work_date->toDateString(),
                        'leave_to' => $entry->work_date->toDateString(),
                    ];
                })
                ->schema(fn (array $arguments): array => [
                    Placeholder::make('cell')
                        ->label('الموظف')
                        ->content(function () use ($arguments): string {
                            $entry = RosterEntry::query()->with('employee')->findOrFail($arguments['entry']);

                            return $entry->employee->full_name.' — '.$entry->work_date->format('Y-m-d');
                        }),
                    Select::make('action')
                        ->label('ماذا تريد؟')
                        ->options(['shift' => 'تغيير النوبة', 'leave' => 'إضافة إجازة'])
                        ->default('shift')
                        ->live()
                        ->required(),
                    Select::make('shift_type_id')
                        ->label('النوبة (فارغ يعني راحة)')
                        ->options(fn (): array => ShiftType::query()->where('is_active', true)->orderBy('starts_at')->pluck('name', 'id')->all())
                        ->nullable()
                        ->visible(fn (Get $get): bool => $get('action') !== 'leave'),
                    Select::make('leave_type_id')
                        ->label('نوع الإجازة')
                        ->options(fn (): array => LeaveType::query()->where('is_active', true)->where('unit', '!=', 'hours')->pluck('name', 'id')->all())
                        ->required()
                        ->visible(fn (Get $get): bool => $get('action') === 'leave'),
                    DatePicker::make('leave_from')->label('من')->native(false)->required()->visible(fn (Get $get): bool => $get('action') === 'leave'),
                    DatePicker::make('leave_to')->label('إلى')->native(false)->required()->visible(fn (Get $get): bool => $get('action') === 'leave'),
                    Textarea::make('reason')
                        ->label('سبب التجاوز (يُطلب عند وجود تحذير)')
                        ->maxLength(500),
                ])
                ->action(function (array $arguments, array $data, Action $action): void {
                    $entry = RosterEntry::query()->with('employee')->findOrFail($arguments['entry']);

                    try {
                        if (($data['action'] ?? 'shift') === 'leave') {
                            $request = app(LeaveRequests::class)->submit(
                                $entry->employee,
                                LeaveType::query()->findOrFail($data['leave_type_id']),
                                CarbonImmutable::parse($data['leave_from']),
                                CarbonImmutable::parse($data['leave_to']),
                                'أُضيفت من جدول النوبات',
                                auth()->user(),
                            );

                            app(LeaveRequests::class)->approve($request, auth()->user(), $data['reason'] ?? null);

                            Notification::make()->title('تمت إضافة الإجازة وخصمها من رصيدها')->success()->send();

                            return;
                        }

                        $shift = filled($data['shift_type_id'] ?? null) ? ShiftType::query()->findOrFail($data['shift_type_id']) : null;

                        app(RosterEditor::class)->setShift($entry, $shift, $data['reason'] ?? null);
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم يُحفظ التعديل')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                        $action->halt();

                        return;
                    }

                    Notification::make()->title('تم تحديث النوبة')->success()->send();
                }),
            Action::make('confirmSwap')
                ->extraAttributes(['class' => 'hidden'])
                ->modalHeading('تبديل النوبتين')
                ->modalSubmitActionLabel('تبديل')
                ->schema(fn (array $arguments): array => [
                    Placeholder::make('pair')
                        ->label('التبديل')
                        ->content(fn (): string => $this->swapSummary($arguments)),
                    Textarea::make('reason')
                        ->label('سبب التبديل (يُطلب عند وجود تحذير)')
                        ->maxLength(500),
                ])
                ->action(function (array $arguments, array $data, Action $action): void {
                    $first = RosterEntry::query()->findOrFail($arguments['first']);
                    $second = RosterEntry::query()->findOrFail($arguments['second']);

                    try {
                        app(RosterEditor::class)->swap($first, $second, $data['reason'] ?? null);
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم يتم التبديل')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                        $action->halt();

                        return;
                    }

                    Notification::make()->title('تم تبديل النوبتين')->success()->send();
                }),
            Action::make('suggestCover')
                ->extraAttributes(['class' => 'hidden'])
                ->modalHeading('اقتراح بديل للنوبة')
                ->modalSubmitActionLabel('تعيين البديل')
                ->fillForm(function (array $arguments): array {
                    $version = $this->getRecord()->latestVersion();

                    $first = RosterEntry::query()
                        ->where('roster_version_id', $version->getKey())
                        ->where('employee_id', (int) $arguments['employee'])
                        ->whereIn('status', [RosterEntry::STATUS_LEAVE, RosterEntry::STATUS_ABSENT])
                        ->orderBy('work_date')
                        ->first();

                    return [
                        'work_date' => $first?->work_date->toDateString(),
                        'shift_type_id' => $first?->shift_type_id,
                    ];
                })
                ->schema(fn (array $arguments): array => [
                    Placeholder::make('who')
                        ->label('الموظف الذي تحتاج نوبته تغطية')
                        ->content(fn (): string => (string) Employee::query()->whereKey($arguments['employee'])->value('full_name')),
                    Select::make('work_date')
                        ->label('اليوم')
                        ->options(fn (): array => $this->dateOptions())
                        ->live()
                        ->required(),
                    Select::make('shift_type_id')
                        ->label('النوبة التي تحتاج تغطية')
                        ->options(fn (): array => ShiftType::query()->where('is_active', true)->orderBy('starts_at')->pluck('name', 'id')->all())
                        ->required(),
                    Select::make('candidate_id')
                        ->label('المقترح للتغطية')
                        ->options(fn (Get $get): array => $this->candidateOptions((int) $arguments['employee'], $get('work_date')))
                        ->searchable()
                        ->required()
                        ->helperText('يظهر من هو في نوبة نهار أو أول ليل أو إجازة في هذا اليوم، ولم يعمل آخر ليل في اليوم السابق.'),
                    Textarea::make('reason')
                        ->label('سبب التجاوز (يُطلب عند وجود تحذير)')
                        ->maxLength(500),
                ])
                ->action(function (array $data, Action $action): void {
                    $candidate = RosterEntry::query()->findOrFail($data['candidate_id']);

                    try {
                        app(RosterEditor::class)->setShift(
                            $candidate,
                            ShiftType::query()->findOrFail($data['shift_type_id']),
                            $data['reason'] ?? null,
                        );
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم يُعيَّن البديل')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                        $action->halt();

                        return;
                    }

                    Notification::make()->title('تم تعيين البديل')->success()->send();
                }),
        ];
    }

    /** The day the day view shows: the picked day when it is in the period, otherwise the first day. */
    private function selectedDay(): CarbonImmutable
    {
        $days = array_keys($this->dateOptions());

        return CarbonImmutable::parse(
            in_array($this->dayDate, $days, true) ? $this->dayDate : $days[0],
        );
    }

    /** @return array<string, string> */
    private function dateOptions(): array
    {
        $roster = $this->getRecord();
        $options = [];

        for ($day = CarbonImmutable::instance($roster->period_start); $day->lte($roster->period_end); $day = $day->addDay()) {
            $options[$day->toDateString()] = $day->format('Y-m-d');
        }

        return $options;
    }

    /**
     * Candidates for a day, as options labelled with their current state.
     *
     * @return array<int, string>
     */
    private function candidateOptions(int $employeeId, ?string $date): array
    {
        if (blank($date)) {
            return [];
        }

        $version = $this->getRecord()->latestVersion();

        return app(RosterSuggester::class)
            ->candidates($version, CarbonImmutable::parse($date), $employeeId)
            ->mapWithKeys(fn (RosterEntry $entry): array => [
                $entry->getKey() => $entry->employee->full_name.' — '.($entry->status === RosterEntry::STATUS_LEAVE ? 'إجازة' : $entry->shiftType->name),
            ])
            ->all();
    }

    /** @param  array<string, mixed>  $arguments */
    private function swapSummary(array $arguments): string
    {
        $describe = function (int $entryId): string {
            $entry = RosterEntry::query()->with(['employee', 'shiftType'])->findOrFail($entryId);

            $state = $entry->status === RosterEntry::STATUS_LEAVE
                ? 'إجازة'
                : ($entry->shift_type_id !== null ? $entry->shiftType->name : 'راحة');

            return $entry->employee->full_name.' ('.$state.' يوم '.$entry->work_date->format('Y-m-d').')';
        };

        return $describe((int) $arguments['first']).'  ↔  '.$describe((int) $arguments['second']);
    }
}
