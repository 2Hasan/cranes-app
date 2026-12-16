<?php

namespace App\Filament\Resources\Rosters\Pages;

use App\Enums\EmployeeStatus;
use App\Exports\RosterExport;
use App\Filament\Concerns\SwapsRosterEntries;
use App\Filament\Resources\Rosters\RosterResource;
use App\Models\CallSign;
use App\Models\Employee;
use App\Models\EmployeeCallSignPin;
use App\Models\LeaveType;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Models\WorkGroup;
use App\Services\AuditLogger;
use App\Services\CallSigns;
use App\Services\LeaveRequests;
use App\Services\RosterApprover;
use App\Services\RosterChecker;
use App\Services\RosterEditor;
use App\Services\RosterGenerator;
use App\Services\RosterGrid;
use App\Services\RosterReportPdf;
use App\Services\RosterSelection;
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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The roster page. The groups' rosters for one period are one roster to the user, so they are shown together and the
 * page's actions apply to all of them. A tap on a shift picks it: a second tap swaps the two, and the bar at the bottom edits the picked
 * one or suggests a cover for it. In the full grid, a tap on a name suggests covers for that person.
 */
class ViewRoster extends ViewRecord
{
    use SwapsRosterEntries;

    protected static string $resource = RosterResource::class;

    protected string $view = 'filament.rosters.view';

    /** 'day' lays one day out as the daily sheet does; 'week' lays seven days out the same way, one under the other; 'matrix' shows every employee across the period. */
    public string $gridMode = 'day';

    /** The day the day view shows, as Y-m-d; empty means the first day of the period. */
    public string $dayDate = '';

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $today = now()->toDateString();

        if (array_key_exists($today, $this->dateOptions())) {
            $this->dayDate = $today;
        }
    }

    public function getTitle(): string
    {
        $roster = $this->getRecord();

        return 'جدول النوبات '.$roster->period_start->format('j/n').' – '.$roster->period_end->format('j/n/Y');
    }

    /** 'approved' when every group's roster for the period is, 'draft' while one is not, 'none' without versions. */
    public function status(): string
    {
        $versions = $this->periodVersions();

        return match (true) {
            $versions->isEmpty() => 'none',
            $versions->every(fn (RosterVersion $version): bool => $version->isApproved()) => 'approved',
            default => 'draft',
        };
    }

    protected function swapRefusal(): ?string
    {
        return $this->status() === 'approved'
            ? 'الجدول معتمد. أنشئ نسخة جديدة من زر «تعديل بنسخة جديدة» لتعديل النوبات.'
            : null;
    }

    /** Opens the shift menu of the picked cell (a shift or a leave), and drops the pick. */
    public function editSwapFirst(): void
    {
        $entryId = $this->swapFirst;
        $this->swapFirst = null;

        if ($entryId !== null) {
            $this->mountAction('editCell', ['entry' => $entryId]);
        }
    }

    /** Opens the cover suggestions for the picked cell's person, and drops the pick. */
    public function coverSwapFirst(): void
    {
        $employeeId = $this->swapFirst === null ? null : RosterEntry::query()->whereKey($this->swapFirst)->value('employee_id');
        $this->swapFirst = null;

        if ($employeeId !== null) {
            $this->mountAction('suggestCover', ['employee' => $employeeId]);
        }
    }

    /** Whether the picked cell is a leave or an absence, so it can be covered. */
    public function swapFirstCanCover(): bool
    {
        return $this->swapFirst !== null
            && RosterEntry::query()->whereKey($this->swapFirst)->whereIn('status', [RosterEntry::STATUS_LEAVE, RosterEntry::STATUS_ABSENT])->exists();
    }

    public function suggestFor(int $employeeId): void
    {
        $this->mountAction('suggestCover', ['employee' => $employeeId]);
    }

    /**
     * Why some names may be missing: active groups with no roster for this period, and shift workers in no group.
     *
     * @return list<string>
     */
    public function missingNotes(): array
    {
        $notes = [];
        $groups = WorkGroup::query()
            ->where('is_active', true)
            ->whereKeyNot($this->periodRosters()->pluck('work_group_id'))
            ->orderBy('name')
            ->pluck('name');

        if ($groups->isNotEmpty()) {
            $notes[] = 'مجموعات ما لها جدول في هذه الفترة: '.$groups->implode('، ').'. تأكد أن لها أعضاء، ثم اضغط «تحديث الأسماء».';
        }

        $ungrouped = Employee::query()
            ->shift()
            ->where('status', EmployeeStatus::Active)
            ->whereDoesntHave('groupAssignments', fn ($assignments) => $assignments
                ->whereNull('ends_on')
                ->orWhereDate('ends_on', '>=', now()->toDateString()))
            ->count();

        if ($ungrouped > 0) {
            $notes[] = $ungrouped.' من موظفي النوبات ما لهم مجموعة، فما يطلعون في الجدول. أضفهم من «المجموعات» ← «الأعضاء».';
        }

        return $notes;
    }

    /** @return array{dates: list<string>, rows: list<array<string, mixed>>, summaries: array<string, list<string>>, groupNames: array<string, string>} */
    public function grid(): array
    {
        $roster = $this->getRecord();
        $version = $roster->latestVersion();

        return $version === null
            ? ['dates' => [], 'rows' => [], 'summaries' => [], 'groupNames' => []]
            : app(RosterGrid::class)->interactive($version, $this->shownVersions(
                CarbonImmutable::instance($roster->period_start),
                CarbonImmutable::instance($roster->period_end),
            ));
    }

    /** @return array<string, string> */
    public function days(): array
    {
        return $this->dateOptions();
    }

    /** @return array<string, mixed> */
    public function dayGrid(): array
    {
        $version = $this->getRecord()->latestVersion();
        $day = $this->selectedDay();

        return $version === null
            ? ['date' => $day->toDateString(), 'groups' => [], 'shifts' => [], 'shift_ids' => [], 'lines' => [], 'away' => []]
            : app(RosterGrid::class)->day($version, $day, $this->shownVersions($day, $day));
    }

    /**
     * The seven days from the chosen day (or fewer, at the end of the period), each laid out as the day view lays one out.
     *
     * @return array{from: string, to: string, days: list<array<string, mixed>>}
     */
    public function weekGrid(): array
    {
        [$from, $to] = $this->weekRange();
        $version = $this->getRecord()->latestVersion();

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $version === null ? [] : app(RosterGrid::class)->week($version, $from, $to, $this->shownVersions($from, $to)),
        ];
    }

    /** Moves the week by the given number of days (7 or -7), and keeps its start inside the period. */
    public function moveWeek(int $days): void
    {
        $dates = array_keys($this->dateOptions());
        $index = array_search($this->selectedDay()->toDateString(), $dates, true);

        $this->dayDate = $dates[max(0, min(count($dates) - 1, $index + $days))];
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
                ->modalContent(fn (): View => view('filament.rosters.findings', $this->checked($this->periodVersions()))),
            Action::make('approve')
                ->label('اعتماد الجدول')
                ->color('success')
                ->icon('heroicon-o-check-badge')
                ->visible(fn (): bool => (auth()->user()?->can('rosters.approve') ?? false) && $this->periodDrafts()->isNotEmpty())
                ->modalDescription(function (): string {
                    $drafts = $this->periodDrafts();
                    $checked = $this->checked($drafts);

                    $warnings = collect($checked['findings'])->pluck('message')->merge(
                        collect($checked['understaffed'])->map(fn (array $shortage): string => $shortage['group'].'، '.$shortage['date'].': نوبة '.$shortage['shift'].' عددها '.$shortage['count'].' والحد الأدنى '.$shortage['minimum']),
                    )->values();

                    return 'يُعتمد جدول: '.$drafts->map(fn (RosterVersion $draft): string => $draft->roster->group->name)->implode('، ').'. '
                        .($warnings->isEmpty()
                            ? 'لا توجد تحذيرات.'
                            : 'تحذيرات ('.$warnings->count().'): '.$warnings->take(20)->implode(' | '));
                })
                ->schema([
                    Textarea::make('reason')
                        ->label('سبب الاعتماد (مطلوب عند وجود تحذيرات)')
                        ->maxLength(500),
                ])
                ->requiresConfirmation()
                ->action(function (array $data, Action $action): void {
                    try {
                        app(RosterApprover::class)->approveAll($this->periodDrafts(), auth()->user(), $data['reason'] ?? null);
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم يُعتمد الجدول')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                        $action->halt();

                        return;
                    }

                    Notification::make()->title('تم اعتماد الجدول')->success()->send();
                }),
            Action::make('updateNames')
                ->label('تحديث الأسماء')
                ->color('gray')
                ->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => (auth()->user()?->can('rosters.manage') ?? false) && $this->status() === 'draft')
                ->action(function (): void {
                    $roster = $this->getRecord();

                    try {
                        $result = app(RosterGenerator::class)->generateAll(
                            CarbonImmutable::instance($roster->period_start),
                            CarbonImmutable::instance($roster->period_end),
                            auth()->user(),
                        );
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم تُحدَّث الأسماء')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->persistent()->send();

                        return;
                    }

                    // A group that already has its roster and needed nothing is not worth a line.
                    $withRoster = $this->periodRosters()->map(fn (Roster $own): string => $own->group->name);
                    $notes = collect($result['skipped'])
                        ->reject(fn (string $reason, string $group): bool => $withRoster->contains($group))
                        ->map(fn (string $reason, string $group): string => $group.': '.$reason)
                        ->values();

                    $changed = $result['added'] + $result['created'] > 0;

                    Notification::make()
                        ->title($changed ? 'تم تحديث الأسماء' : 'ما فيه أسماء ناقصة')
                        ->body($notes->implode(' • '))
                        ->status($changed ? 'success' : 'warning')
                        ->send();
                }),
            Action::make('callSigns')
                ->label('توزيع النداءات')
                ->color('gray')
                ->icon('heroicon-o-signal')
                ->visible(fn (): bool => (auth()->user()?->can('rosters.manage') ?? false) && $this->periodDrafts()->isNotEmpty())
                ->requiresConfirmation()
                ->modalDescription('تُوزَّع أسماء النداء من جديد على المسودات. أي نداء غيّرته يدوياً في المسودة يُستبدل.')
                ->action(function (): void {
                    if (! CallSign::query()->where('is_active', true)->exists() && ! EmployeeCallSignPin::query()->where('enabled', true)->exists()) {
                        Notification::make()->title('لا توجد أسماء نداء')->body('أضفها من «أسماء النداء» ثم أعد المحاولة.')->warning()->send();

                        return;
                    }

                    foreach ($this->periodDrafts() as $draft) {
                        app(CallSigns::class)->plan($draft);
                        app(AuditLogger::class)->record(action: 'call_sign.replan', subject: $draft);
                    }

                    Notification::make()->title('تم توزيع النداءات')->success()->send();
                }),
            Action::make('deleteDraft')
                ->label('حذف المسودة')
                ->color('danger')
                ->visible(fn (): bool => (auth()->user()?->can('rosters.manage') ?? false) && $this->deletableRosters()->isNotEmpty())
                ->requiresConfirmation()
                ->modalDescription('تُحذف مسودات كل المجموعات لهذه الفترة ونوباتها نهائياً. الجداول التي اعتُمدت من قبل لا تُحذف.')
                ->action(function (): void {
                    try {
                        DB::transaction(function (): void {
                            foreach ($this->deletableRosters() as $roster) {
                                app(RosterVersioner::class)->deleteDraft($roster, auth()->user());
                            }
                        });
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
                ->visible(fn (): bool => (auth()->user()?->can('rosters.manage') ?? false)
                    && $this->periodVersions()->contains(fn (RosterVersion $version): bool => $version->isApproved()))
                ->schema([
                    Textarea::make('reason')
                        ->label('سبب التعديل على الجدول المعتمد')
                        ->required()
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    try {
                        DB::transaction(function () use ($data): void {
                            foreach ($this->periodVersions()->filter(fn (RosterVersion $version): bool => $version->isApproved()) as $version) {
                                app(RosterVersioner::class)->newDraft($version->roster, auth()->user(), $data['reason']);
                            }
                        });
                    } catch (ValidationException $exception) {
                        Notification::make()->title('لم تُنشأ النسخة')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

                        return;
                    }

                    Notification::make()->title('أُنشئت نسخة مسودة جديدة')->success()->send();
                }),
            Action::make('diff')
                ->label('مقارنة بالنسخة السابقة')
                ->color('gray')
                ->visible(fn (): bool => $this->revisedRosters()->isNotEmpty())
                ->modalHeading('الفروق بين النسختين')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('إغلاق')
                ->modalContent(function (): View {
                    $older = $newer = null;
                    $changes = [];

                    foreach ($this->revisedRosters() as $roster) {
                        $latest = $roster->latestVersion();
                        $previous = $roster->versions()->where('version_no', $latest->version_no - 1)->first();

                        if ($previous === null) {
                            continue;
                        }

                        $older ??= $previous;
                        $newer ??= $latest;
                        $changes = [...$changes, ...app(RosterVersioner::class)->diff($previous, $latest)];
                    }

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
                        'labels' => $labels + RosterVersioner::namedOffLabels($changes),
                    ]);
                }),
            Action::make('pdf')
                ->label('تصدير PDF')
                ->color('gray')
                ->action(fn (Roster $record) => response()->streamDownload(function () use ($record): void {
                    echo app(RosterReportPdf::class)->render($record->latestVersion(), $this->wholePeriodVersions());
                }, 'roster-'.$record->getKey().'.pdf', ['Content-Type' => 'application/pdf'])),
            Action::make('excel')
                ->label('تصدير Excel')
                ->color('gray')
                ->action(fn (Roster $record) => Excel::download(
                    new RosterExport($record->latestVersion(), app(RosterGrid::class), $this->wholePeriodVersions()),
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
            Action::make('suggestCover')
                ->extraAttributes(['class' => 'hidden'])
                ->modalHeading('اقتراح بديل للنوبة')
                ->modalSubmitActionLabel('تعيين البديل')
                ->fillForm(function (array $arguments): array {
                    $version = $this->versionOf((int) $arguments['employee']);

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

    /**
     * The versions on show by date: this roster's, and the other groups' beside it.
     *
     * @return array<string, list<int>>
     */
    private function shownVersions(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return app(RosterSelection::class)->alongside($this->getRecord(), $from, $to);
    }

    /** @return array<string, list<int>> */
    private function wholePeriodVersions(): array
    {
        $roster = $this->getRecord();

        return $this->shownVersions(
            CarbonImmutable::instance($roster->period_start),
            CarbonImmutable::instance($roster->period_end),
        );
    }

    /**
     * One roster for each group of this period, in the groups' order; this one stands for its own group.
     *
     * @return Collection<int, Roster>
     */
    private function periodRosters(): Collection
    {
        $record = $this->getRecord();

        return $record->samePeriod()
            ->with(['group', 'versions'])
            ->orderBy('id')
            ->get()
            ->groupBy('work_group_id')
            ->map(fn (Collection $own): Roster => $own->firstWhere('id', $record->getKey()) ?? $own->last())
            ->sortBy(fn (Roster $roster): string => $roster->group->name)
            ->values();
    }

    /** @return Collection<int, RosterVersion> The newest version of each of them. */
    private function periodVersions(): Collection
    {
        return $this->periodRosters()
            ->map(function (Roster $roster): ?RosterVersion {
                $latest = $roster->versions->sortBy('version_no')->last();

                return $latest?->setRelation('roster', $roster);
            })
            ->filter()
            ->values();
    }

    /** @return Collection<int, RosterVersion> */
    private function periodDrafts(): Collection
    {
        return $this->periodVersions()->reject(fn (RosterVersion $version): bool => $version->isApproved())->values();
    }

    /** @return Collection<int, Roster> Every roster of the period that was never approved. */
    private function deletableRosters(): Collection
    {
        return $this->getRecord()->samePeriod()
            ->whereDoesntHave('versions', fn ($versions) => $versions->where('status', RosterVersion::STATUS_APPROVED))
            ->get();
    }

    /** @return Collection<int, Roster> The period's rosters that have more than one version. */
    private function revisedRosters(): Collection
    {
        return $this->periodRosters()->filter(fn (Roster $roster): bool => $roster->versions->count() >= 2)->values();
    }

    /**
     * The findings and shortages of several versions together.
     *
     * @param  Collection<int, RosterVersion>  $versions
     * @return array{findings: list<array<string, mixed>>, understaffed: list<array<string, mixed>>}
     */
    private function checked(Collection $versions): array
    {
        $findings = [];
        $understaffed = [];

        foreach ($versions as $version) {
            $checked = app(RosterChecker::class)->check($version);
            $findings = [...$findings, ...$checked['findings']];
            $understaffed = [...$understaffed, ...array_map(
                fn (array $shortage): array => [...$shortage, 'group' => $version->roster->group->name],
                $checked['understaffed'],
            )];
        }

        return ['findings' => $findings, 'understaffed' => $understaffed];
    }

    /** The version on show that holds this person's shifts: a cover is arranged inside their own group's roster. */
    private function versionOf(int $employeeId): ?RosterVersion
    {
        $roster = $this->getRecord();
        $own = $roster->latestVersion();
        $versions = $this->shownVersions(
            CarbonImmutable::instance($roster->period_start),
            CarbonImmutable::instance($roster->period_end),
        );

        if ($own?->entries()->where('employee_id', $employeeId)->exists()) {
            return $own;
        }

        return RosterVersion::query()
            ->whereKey(array_unique(array_merge(...array_values($versions))))
            ->whereHas('entries', fn ($entries) => $entries->where('employee_id', $employeeId))
            ->latest('id')
            ->first() ?? $own;
    }

    /** The day the day view shows: the picked day when it is in the period, otherwise the first day. */
    private function selectedDay(): CarbonImmutable
    {
        $days = array_keys($this->dateOptions());

        return CarbonImmutable::parse(
            in_array($this->dayDate, $days, true) ? $this->dayDate : $days[0],
        );
    }

    /**
     * The first and last day of the week shown: seven days from the selected day, ending at the period's end.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function weekRange(): array
    {
        $from = $this->selectedDay();
        $periodEnd = CarbonImmutable::instance($this->getRecord()->period_end);
        $to = $from->addDays(6);

        return [$from, $to->gt($periodEnd) ? $periodEnd : $to];
    }

    /** @return array<string, string> */
    private function dateOptions(): array
    {
        $roster = $this->getRecord();
        $options = [];

        for ($day = CarbonImmutable::instance($roster->period_start); $day->lte($roster->period_end); $day = $day->addDay()) {
            $options[$day->toDateString()] = $day->locale('ar')->translatedFormat('l').' '.$day->format('j/n/Y');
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

        $version = $this->versionOf($employeeId);

        return app(RosterSuggester::class)
            ->candidates($version, CarbonImmutable::parse($date), $employeeId)
            ->mapWithKeys(fn (RosterEntry $entry): array => [
                $entry->getKey() => $entry->employee->full_name.' — '.($entry->status === RosterEntry::STATUS_LEAVE ? 'إجازة' : $entry->shiftType->name),
            ])
            ->all();
    }
}
