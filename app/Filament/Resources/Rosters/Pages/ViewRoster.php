<?php

namespace App\Filament\Resources\Rosters\Pages;

use App\Enums\EmployeeStatus;
use App\Exports\RosterExport;
use App\Filament\Concerns\ApprovesRosterChanges;
use App\Filament\Concerns\EditsRosterEntries;
use App\Filament\Concerns\GivesOwedLeave;
use App\Filament\Concerns\WritesDayNotes;
use App\Filament\Resources\CallSigns\CallSignResource;
use App\Filament\Resources\Rosters\RosterResource;
use App\Filament\Resources\WorkGroups\WorkGroupResource;
use App\Models\CallSign;
use App\Models\Employee;
use App\Models\EmployeeCallSignPin;
use App\Models\EmployeeGroupAssignment;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Services\CallSigns;
use App\Services\DailySheet;
use App\Services\GroupMembership;
use App\Services\RosterChanges;
use App\Services\RosterGenerator;
use App\Services\RosterGrid;
use App\Services\RosterPeriod;
use App\Services\RosterReportPdf;
use App\Services\RosterSelection;
use App\Services\RosterVersioner;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The roster page. The groups' rosters for one period are one roster to the user, so they are shown together and every
 * action applies to all of them. A draft is changed by tapping people. An approved roster is changed after pressing
 * «تعديل», and what changed waits on top of it until it is approved too.
 */
class ViewRoster extends ViewRecord
{
    use ApprovesRosterChanges;
    use EditsRosterEntries;
    use GivesOwedLeave;
    use WritesDayNotes;

    protected static string $resource = RosterResource::class;

    protected string $view = 'filament.rosters.view';

    /**
     * 'day' lays one day out as the daily sheet does; 'week' lays seven days out one under the other, and 'all' every day
     * of the period or those between two dates; 'month' has a line for each person across the period.
     */
    #[Url(as: 'view')]
    public string $gridMode = 'day';

    /** The day the day view shows, as Y-m-d; empty means the first day of the period. */
    #[Url(as: 'day')]
    public string $dayDate = '';

    /** The first day of the 'all' view, as Y-m-d. */
    #[Url(as: 'from')]
    public string $fromDate = '';

    /** The last day of the 'all' view, as Y-m-d. */
    #[Url(as: 'to')]
    public string $toDate = '';

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->record = $this->getRecord()->inUse();

        $dates = $this->dates();
        $today = now()->toDateString();

        if (! in_array($this->dayDate, $dates, true)) {
            $this->dayDate = in_array($today, $dates, true) ? $today : '';
        }

        $this->updatedGridMode();
    }

    /** The 'all' view starts with every day of the period. */
    public function updatedGridMode(): void
    {
        if ($this->gridMode === 'all') {
            $this->updatedFromDate();
        }
    }

    /** The last day follows the first one when they cross. */
    public function updatedFromDate(): void
    {
        $this->keepRangeInPeriod();
        $this->toDate = max($this->fromDate, $this->toDate);
    }

    /** The first day follows the last one when they cross. */
    public function updatedToDate(): void
    {
        $this->keepRangeInPeriod();
        $this->fromDate = min($this->fromDate, $this->toDate);
    }

    public function showWholePeriod(): void
    {
        $this->fromDate = $this->toDate = '';
        $this->keepRangeInPeriod();
    }

    /** An empty date, or one outside the period, goes back to its end of the period. */
    private function keepRangeInPeriod(): void
    {
        $dates = $this->dates();

        $this->fromDate = in_array($this->fromDate, $dates, true) ? $this->fromDate : $dates[0];
        $this->toDate = in_array($this->toDate, $dates, true) ? $this->toDate : $dates[count($dates) - 1];
    }

    public function getTitle(): string|Htmlable
    {
        $roster = $this->getRecord();

        return 'جدول النوبات '.$roster->period_start->format('j/n').' – '.$roster->period_end->format('j/n/Y');
    }

    public function status(): string
    {
        return $this->period()->status();
    }

    /** What the page says under its title about the state of the roster and the next step. */
    public function hint(): string
    {
        return match (true) {
            $this->status() === RosterPeriod::EMPTY => 'لا توجد نوبات في هذا الجدول.',
            ! self::canManage() => '',
            $this->status() === RosterPeriod::PENDING => 'التعديلات لا تظهر في جدول المشاركة ولا للموظفين حتى تُعتمد.',
            $this->status() === RosterPeriod::DRAFT => 'اضغط على موظف لتبديله أو نقله أو إعطائه إجازة، ثم اعتمد الجدول.',
            $this->editing => 'اضغط على موظف لتبديله أو نقله أو إعطائه إجازة.',
            $this->gridMode !== 'month' => 'اضغط على موظف أو أكثر لكتابة مهمة تحت أسمائهم. لتغيير النوبات اضغط «تعديل».',
            default => '',
        };
    }

    protected function swapRefusal(): ?string
    {
        return match (true) {
            ! self::canManage() => 'ليست لديك صلاحية تعديل الجدول.',
            $this->status() === RosterPeriod::APPROVED && ! $this->editing => 'الجدول معتمد. اضغط «تعديل» أولاً.',
            default => null,
        };
    }

    protected function swapTarget(RosterEntry $entry): RosterEntry
    {
        return app(RosterVersioner::class)->draftEntry($entry, auth()->user(), 'تعديل من صفحة الجدول');
    }

    /** @return list<int> */
    protected function versionsOn(CarbonImmutable $day): array
    {
        return app(RosterSelection::class)->alongside($this->getRecord(), $day, $day)[$day->toDateString()];
    }

    protected function noteDay(): CarbonImmutable
    {
        return $this->selectedDay();
    }

    /** @return Collection<int, RosterVersion> */
    public function drafts(): Collection
    {
        return $this->period()->drafts();
    }

    public function canEditNow(): bool
    {
        return $this->swapRefusal() === null;
    }

    /**
     * Why someone may be missing from the roster: active groups that are not on it on some of its days, people who join a
     * group after its first day, and shift staff in no group. Also the groups shown from a draft of another period,
     * which an approval here leaves out, and who is left without a call sign.
     *
     * @return array{late: list<string>, groups: list<string>, elsewhere: list<array{group: string, period: string, url: string}>, ungrouped: int, unsigned: list<string>}
     */
    public function missing(): array
    {
        $from = CarbonImmutable::instance($this->getRecord()->period_start);
        $to = CarbonImmutable::instance($this->getRecord()->period_end);

        return [
            'late' => app(GroupMembership::class)->lateJoiners($from)
                ->filter(fn (EmployeeGroupAssignment $placement): bool => $placement->starts_on->lte($to))
                ->map(fn (EmployeeGroupAssignment $placement): string => $placement->employee->full_name.' ('.$placement->starts_on->format('j/n').')')
                ->values()
                ->all(),
            'groups' => app(RosterGenerator::class)->groupsWithout($from, $to),
            'elsewhere' => $this->period()->draftsOfOtherPeriods()
                ->map(fn (Roster $roster): array => [
                    'group' => $roster->group->name,
                    'period' => $roster->period_start->format('j/n').' – '.$roster->period_end->format('j/n/Y'),
                    'url' => self::getUrl(['record' => $roster]),
                ])
                ->all(),
            'ungrouped' => Employee::query()
                ->shift()
                ->where('status', EmployeeStatus::Active)
                ->whereDoesntHave('groupAssignments', fn ($assignments) => $assignments
                    ->whereNull('ends_on')
                    ->orWhereDate('ends_on', '>=', now()->toDateString()))
                ->count(),
            'unsigned' => app(CallSigns::class)->withoutSign($this->period()->versions()),
        ];
    }

    public function groupsUrl(): ?string
    {
        return WorkGroupResource::canViewAny() ? WorkGroupResource::getUrl('index') : null;
    }

    public function callSignsUrl(): ?string
    {
        return CallSignResource::canViewAny() ? CallSignResource::getUrl('index') : null;
    }

    /** @return array<string, mixed> The whole period, a line for each person. */
    public function grid(): array
    {
        return app(RosterGrid::class)->build(app(RosterSelection::class)->period($this->getRecord()));
    }

    /**
     * The days on the page: the chosen one, or in the week view the seven from it, or fewer at the end of the period. The
     * 'all' view has those between its two dates.
     *
     * @return list<array<string, mixed>>
     */
    public function sheets(): array
    {
        $from = $this->gridMode === 'all' ? CarbonImmutable::parse($this->fromDate) : $this->selectedDay();
        $to = match ($this->gridMode) {
            'all' => CarbonImmutable::parse($this->toDate),
            'week' => $from->addDays(6)->min(CarbonImmutable::instance($this->getRecord()->period_end)),
            default => $from,
        };

        return app(DailySheet::class)->days(app(RosterSelection::class)->alongside($this->getRecord(), $from, $to));
    }

    /** @return list<string> Every date of the period. */
    public function dates(): array
    {
        $roster = $this->getRecord();
        $dates = [];

        for ($day = CarbonImmutable::instance($roster->period_start); $day->lte($roster->period_end); $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /** The day shown: the picked one when it is in the period, otherwise the first day. */
    public function selectedDay(): CarbonImmutable
    {
        $dates = $this->dates();

        return CarbonImmutable::parse(in_array($this->dayDate, $dates, true) ? $this->dayDate : $dates[0]);
    }

    public function goTo(string $date): void
    {
        if (in_array($date, $this->dates(), true)) {
            $this->dayDate = $date;
        }
    }

    /** Moves the shown day by a number of days, and keeps it inside the period. */
    public function moveDays(int $days): void
    {
        $dates = $this->dates();
        $index = array_search($this->selectedDay()->toDateString(), $dates, true);

        $this->dayDate = $dates[max(0, min(count($dates) - 1, $index + $days))];
    }

    /** Opens a person's day from the month view. */
    public function openDay(string $date): void
    {
        $this->gridMode = 'day';
        $this->goTo($date);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->approveAction(),
            Action::make('edit')
                ->label('تعديل')
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => self::canManage() && $this->status() === RosterPeriod::APPROVED && ! $this->editing)
                ->action(fn () => $this->setEditing(true)),
            Action::make('stopEditing')
                ->label('إنهاء التعديل')
                ->color('gray')
                ->visible(fn (): bool => $this->status() === RosterPeriod::APPROVED && $this->editing)
                ->action(fn () => $this->setEditing(false)),
            $this->discardChangesAction(),
            ActionGroup::make([
                Action::make('updateNames')
                    ->label('تحديث الأسماء')
                    ->icon('heroicon-o-user-plus')
                    ->visible(fn (): bool => self::canManage())
                    ->action(fn () => $this->updateNames()),
                Action::make('callSigns')
                    ->label('توزيع النداءات من جديد')
                    ->icon('heroicon-o-signal')
                    ->visible(fn (): bool => self::canManage() && $this->status() !== RosterPeriod::EMPTY)
                    ->requiresConfirmation()
                    ->modalDescription(fn (): string => 'يأخذ كل موظف في النوبة نداءً لا يتكرر، ومن له نداء مثبّت يبقى نداؤه. أي نداء غيّرته يدوياً يُستبدل.'
                        .($this->period()->wasApproved() ? ' تتغير النوبات القادمة فقط، وتنتظر اعتمادك.' : ''))
                    ->modalSubmitActionLabel('توزيع')
                    ->action(fn () => $this->planCallSigns()),
                Action::make('findings')
                    ->label('المخالفات والنقص')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->modalHeading('المخالفات والنقص')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('إغلاق')
                    ->modalContent(fn (): View => view('filament.rosters.approval', [
                        ...$this->checked($this->period()->versions()),
                        'changes' => [],
                        'isFirst' => null,
                    ])),
                Action::make('diff')
                    ->label('مقارنة بالنسخة السابقة')
                    ->icon('heroicon-o-arrows-right-left')
                    ->visible(fn (): bool => $this->period()->versions()->contains(fn (RosterVersion $version): bool => $version->version_no > 1))
                    ->modalHeading('الفروق عن النسخة السابقة')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('إغلاق')
                    ->modalContent(fn (): View => view('filament.rosters.changes', [
                        'changes' => app(RosterChanges::class)->describe($this->period()->versions()),
                        'signs' => app(RosterChanges::class)->signs($this->period()->versions()),
                    ])),
                ActionGroup::make([
                    Action::make('pdf')
                        ->label('تنزيل PDF')
                        ->icon('heroicon-o-document-arrow-down')
                        ->action(fn () => response()->streamDownload(function (): void {
                            echo app(RosterReportPdf::class)->render($this->getRecord());
                        }, $this->fileName().'.pdf', ['Content-Type' => 'application/pdf'])),
                    Action::make('excel')
                        ->label('تنزيل Excel')
                        ->icon('heroicon-o-table-cells')
                        ->action(fn () => Excel::download(new RosterExport($this->grid()), $this->fileName().'.xlsx')),
                ])->dropdown(false),
                ActionGroup::make([
                    Action::make('deleteDraft')
                        ->label('حذف المسودة')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->visible(fn (): bool => self::canManage() && $this->period()->deletable()->isNotEmpty())
                        ->requiresConfirmation()
                        ->modalDescription('تُحذف مسودة هذه الفترة ونوباتها لكل المجموعات نهائياً. الجدول الذي اعتُمد من قبل لا يُحذف.')
                        ->modalSubmitActionLabel('حذف')
                        ->action(fn () => $this->deleteDraft()),
                    Action::make('deleteApproved')
                        ->label('حذف الجدول المعتمد')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->visible(fn (): bool => (auth()->user()?->hasRole('admin') ?? false) && $this->period()->wasApproved())
                        ->requiresConfirmation()
                        ->modalHeading(fn (): string => 'حذف جدول '.$this->getRecord()->period_start->format('j/n').' – '.$this->getRecord()->period_end->format('j/n/Y'))
                        ->modalDescription(fn (): string => $this->deletionWarning())
                        ->modalSubmitActionLabel('حذف نهائياً')
                        ->schema([
                            Textarea::make('reason')
                                ->label('سبب الحذف')
                                ->required()
                                ->maxLength(500),
                        ])
                        ->action(fn (array $data, Action $action) => $this->deleteApproved($data['reason'], $action)),
                ])->dropdown(false),
            ])
                ->label('المزيد')
                ->icon('heroicon-o-ellipsis-horizontal')
                ->color('gray')
                ->button(),
        ];
    }

    /** Puts those who join a group after the first day on the roster from its start. */
    public function bringForwardAction(): Action
    {
        return Action::make('bringForward')
            ->label('إضافتهم من بداية الجدول')
            ->visible(fn (): bool => self::canManage())
            ->requiresConfirmation()
            ->modalHeading('إضافة الأسماء من بداية الجدول')
            ->modalDescription(fn (): string => 'يصبح انضمامهم إلى مجموعاتهم من '.$this->getRecord()->period_start->format('j/n/Y').'، أو من تاريخ مباشرتهم إن كان بعده.')
            ->modalSubmitActionLabel('إضافة')
            ->action(function (): void {
                try {
                    DB::transaction(function (): void {
                        app(GroupMembership::class)->bringForward(CarbonImmutable::instance($this->getRecord()->period_start));
                        app(RosterGenerator::class)->updateNames($this->getRecord(), auth()->user());
                    });
                } catch (ValidationException $exception) {
                    $this->notifyRefused('لم تُضَف الأسماء', $exception);

                    return;
                }

                Notification::make()->title('أُضيفت الأسماء من بداية الجدول')->success()->send();
            });
    }

    private function updateNames(): void
    {
        try {
            $result = app(RosterGenerator::class)->updateNames($this->getRecord(), auth()->user());
        } catch (ValidationException $exception) {
            $this->notifyRefused('لم تُحدَّث الأسماء', $exception);

            return;
        }

        $count = count($result['names']);
        $notes = [
            ...($count === 0 ? [] : [implode('، ', $result['names']).'.']),
            ...collect($result['skipped'])->map(fn (string $reason, string $group): string => $group.': '.$reason)->values(),
        ];

        Notification::make()
            ->title($count === 0 ? 'كل الأسماء موجودة' : 'أُضيف '.$count.' من الأسماء')
            ->body(implode(' ', $notes))
            ->status($count > 0 || $result['skipped'] === [] ? 'success' : 'warning')
            ->send();
    }

    private function planCallSigns(): void
    {
        if (! CallSign::query()->where('is_active', true)->exists() && ! EmployeeCallSignPin::query()->where('enabled', true)->exists()) {
            Notification::make()->title('لا توجد أسماء نداء')->body('أضفها من «أسماء النداء» ثم أعد المحاولة.')->warning()->send();

            return;
        }

        DB::transaction(function (): void {
            app(CallSigns::class)->replan($this->period()->versions()->map(
                fn (RosterVersion $version): RosterVersion => app(RosterVersioner::class)->newDraft($version->roster, auth()->user(), 'توزيع النداءات من جديد'),
            ));
        });

        $this->dropUnchangedDrafts();

        $unsigned = app(CallSigns::class)->withoutSign($this->period()->versions());

        Notification::make()
            ->title($this->status() === RosterPeriod::APPROVED ? 'النداءات موزّعة من قبل، ولم يتغير شيء' : 'تم توزيع النداءات')
            ->body(match (true) {
                $unsigned !== [] => 'النداءات أقل من موظفي النوبة، فبقي بلا نداء: '.implode('، ', $unsigned).'.',
                $this->status() === RosterPeriod::PENDING => 'اعتمد التعديلات لتظهر في جدول المشاركة.',
                default => null,
            })
            ->status($unsigned === [] ? 'success' : 'warning')
            ->send();
    }

    private function deleteDraft(): void
    {
        try {
            DB::transaction(function (): void {
                foreach ($this->period()->deletable() as $roster) {
                    app(RosterVersioner::class)->deleteDraft($roster, auth()->user());
                }
            });
        } catch (ValidationException $exception) {
            $this->notifyRefused('لم تُحذف المسودة', $exception);

            return;
        }

        Notification::make()->title('حُذفت المسودة')->success()->send();

        $this->redirect(RosterResource::getUrl('index'));
    }

    private function deletionWarning(): string
    {
        $covers = $this->period()->approvedCovers();

        return 'يُحذف جدول هذه الفترة لكل المجموعات بكل نسخه ونداءاته، ولا يمكن استرجاعه. تختفي نوباته من التقارير ومن صفحات الموظفين. الإجازات والنقاط والملاحظات تبقى.'
            .($covers > 0 ? " في الفترة أيام تغطية معتمدة: {$covers}، ولا تظهر في الجدول الجديد إلا إذا أُضيفت من جديد." : '');
    }

    private function deleteApproved(string $reason, Action $action): void
    {
        try {
            app(RosterVersioner::class)->deletePeriod($this->getRecord(), auth()->user(), $reason);
        } catch (ValidationException $exception) {
            $this->notifyRefused('لم يُحذف الجدول', $exception);

            $action->halt();
        }

        Notification::make()->title('حُذف الجدول')->success()->send();

        $this->redirect(RosterResource::getUrl('index'));
    }

    private function period(): RosterPeriod
    {
        return new RosterPeriod($this->getRecord());
    }

    private function fileName(): string
    {
        $roster = $this->getRecord();

        return 'roster-'.$roster->period_start->format('Y-m-d').'_'.$roster->period_end->format('Y-m-d');
    }

    private static function canManage(): bool
    {
        return auth()->user()?->can('rosters.manage') ?? false;
    }
}
