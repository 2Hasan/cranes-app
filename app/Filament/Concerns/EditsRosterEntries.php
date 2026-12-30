<?php

namespace App\Filament\Concerns;

use App\Models\CallSign;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\RosterEntry;
use App\Models\ShiftType;
use App\Services\ArabicCount;
use App\Services\CallSigns;
use App\Services\CompensatoryDays;
use App\Services\LeaveAvailability;
use App\Services\LeaveLedger;
use App\Services\LeaveRequests;
use App\Services\RosterEditor;
use App\Services\RosterSuggester;
use App\Services\Schedule;
use App\Services\SheetLayout;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Editing the roster by tapping a person. A second tap on someone else swaps the two, and the panel at the bottom moves
 * the picked one to another shift or to rest, gives them a leave, changes their call sign, swaps it with someone's or
 * finds them a cover. Shared by the roster page and the shared daily sheet.
 */
trait EditsRosterEntries
{
    /** The person picked, waiting for a second one to swap with or for a choice in the panel; null when none is. */
    #[Locked]
    public ?int $swapFirst = null;

    /** Whether the next tap takes the call sign of the picked person, and not their shift. */
    #[Locked]
    public bool $swapsSign = false;

    /**
     * The last swap or move made and not yet undone: the entries as they were, the reason given, and its text for the
     * bar, with a note when it takes someone's day off. A swap of call signs says so, and is undone by swapping them again.
     *
     * @var array{entries: list<array<string, mixed>>, reason: ?string, label: string, title: string, note?: ?string, signs?: bool}|null
     */
    #[Locked]
    public ?array $lastSwap = null;

    /** Why the shifts on the page cannot be changed now, or null when they can. */
    abstract protected function swapRefusal(): ?string;

    /** The entry a change writes to when this one is picked. */
    abstract protected function swapTarget(RosterEntry $entry): RosterEntry;

    /** @return list<int> The versions on show on a day, of every group. */
    abstract protected function versionsOn(CarbonImmutable $day): array;

    /** Runs after a change was taken back, so a page can drop a draft that is left without one. */
    abstract protected function afterUndo(): void;

    /**
     * The first tap picks a person and the second tap swaps the two. A swap that needs nothing confirmed is made at
     * once and can be undone. One that ends a leave, an absence or a cover, or breaks a warning rule, asks first.
     */
    public function clickCell(int $entryId): void
    {
        if ($this->refuseWhenLocked()) {
            return;
        }

        $this->lastSwap = null;

        if ($this->swapFirst === null || $this->swapFirst === $entryId) {
            $this->swapFirst = $this->swapFirst === null ? $entryId : null;
            $this->swapsSign = false;

            return;
        }

        $pair = ['first' => $this->swapFirst, 'second' => $entryId];
        $swapsSign = $this->swapsSign;
        $this->clearSwapFirst();

        if ($swapsSign) {
            $this->swapSigns($pair['first'], $pair['second']);

            return;
        }

        $first = $this->entryWithLeave($pair['first']);
        $second = $this->entryWithLeave($pair['second']);

        if ($first->stateLabel() === $second->stateLabel() && $first->stateKey() === $second->stateKey()) {
            Notification::make()->title('الاثنان على النوبة نفسها')->body('اختر شخصين على نوبتين مختلفتين.')->warning()->send();

            return;
        }

        if ($this->needsConfirmation($first) || $this->needsConfirmation($second)) {
            $this->mountAction('confirmSwap', $pair);

            return;
        }

        try {
            $this->swapEntries($pair['first'], $pair['second']);
        } catch (ValidationException $exception) {
            if (array_key_exists('reason', $exception->errors())) {
                $this->mountAction('confirmSwap', $pair);

                return;
            }

            $this->notifyRefused('لم يتم التبديل', $exception);
        }
    }

    public function confirmSwapAction(): Action
    {
        return Action::make('confirmSwap')
            ->modalHeading('تبديل النوبتين')
            ->modalSubmitActionLabel('تبديل')
            ->schema(fn (array $arguments): array => [
                Placeholder::make('pair')
                    ->label('التبديل')
                    ->content(fn (): string => $this->describeEntry((int) $arguments['first']).'  ↔  '.$this->describeEntry((int) $arguments['second'])),
                ...$this->confirmationFields([(int) $arguments['first'], (int) $arguments['second']]),
            ])
            ->action(function (array $arguments, array $data, Action $action): void {
                try {
                    $this->swapEntries((int) $arguments['first'], (int) $arguments['second'], $data['reason'] ?? null);
                } catch (ValidationException $exception) {
                    $this->notifyRefused('لم يتم التبديل', $exception);

                    $action->halt();
                }
            });
    }

    /**
     * Moves the picked person to a place with nobody on it: a shift, or a day off under the name of its column. The
     * move stays on the same day; the pick is kept when the place is on another one.
     */
    public function moveHere(string $date, ?int $shiftTypeId, ?string $offLabel = null): void
    {
        if ($this->refuseWhenLocked() || $this->swapFirst === null) {
            return;
        }

        $this->lastSwap = null;
        $entry = $this->entryWithLeave($this->swapFirst);

        if ($entry->work_date->toDateString() !== $date) {
            Notification::make()->title('النقل يكون في اليوم نفسه')->body('للتبديل بين يومين اضغط على شخص في اليوم الآخر.')->warning()->send();

            return;
        }

        $this->swapFirst = null;
        $offLabel = $shiftTypeId === null ? Str::limit($offLabel ?? 'راحة', 40, '') : null;

        $isThere = $shiftTypeId === null
            ? $entry->stateKey() === RosterEntry::STATUS_OFF && $entry->stateLabel() === $offLabel
            : $entry->isOnShift() && $entry->status === RosterEntry::STATUS_SCHEDULED && (int) $entry->shift_type_id === $shiftTypeId;

        if ($isThere) {
            Notification::make()->title('الموظف في هذا المكان الآن')->warning()->send();

            return;
        }

        $move = ['entry' => $entry->getKey(), 'shift' => $shiftTypeId, 'off' => $offLabel];

        if ($this->needsConfirmation($entry)) {
            $this->mountAction('confirmMove', $move);

            return;
        }

        try {
            $this->moveEntry($entry->getKey(), $shiftTypeId, $offLabel);
        } catch (ValidationException $exception) {
            if (array_key_exists('reason', $exception->errors())) {
                $this->mountAction('confirmMove', $move);

                return;
            }

            $this->notifyRefused('لم يتم النقل', $exception);
        }
    }

    public function confirmMoveAction(): Action
    {
        return Action::make('confirmMove')
            ->modalHeading('نقل الموظف')
            ->modalSubmitActionLabel('نقل')
            ->schema(fn (array $arguments): array => [
                Placeholder::make('move')
                    ->label('النقل')
                    ->content(fn (): string => $this->describeEntry((int) $arguments['entry']).'  إلى  '
                        .($arguments['shift'] === null ? $arguments['off'] : ShiftType::query()->whereKey($arguments['shift'])->value('name'))),
                ...$this->confirmationFields([(int) $arguments['entry']]),
            ])
            ->action(function (array $arguments, array $data, Action $action): void {
                try {
                    $this->moveEntry(
                        (int) $arguments['entry'],
                        $arguments['shift'] === null ? null : (int) $arguments['shift'],
                        $arguments['off'],
                        $data['reason'] ?? null,
                    );
                } catch (ValidationException $exception) {
                    $this->notifyRefused('لم يتم النقل', $exception);

                    $action->halt();
                }
            });
    }

    /** Makes the next tap swap the picked person's call sign, and only that, with whoever is tapped. */
    public function startSignSwap(): void
    {
        $this->swapsSign = $this->picked()['can_sign'] ?? false;
    }

    /** Opens one of the panel's windows for the picked person: giveLeave, changeSign or suggestCover. */
    public function openForPicked(string $action): void
    {
        if ($this->swapFirst === null || ! in_array($action, ['giveLeave', 'changeSign', 'suggestCover'], true) || $this->refuseWhenLocked()) {
            return;
        }

        $this->mountAction($action, ['entry' => $this->swapFirst]);
    }

    /** Submits and approves a leave in one step. The roster changes with it, an approved one included. */
    public function giveLeaveAction(): Action
    {
        return Action::make('giveLeave')
            ->modalHeading('إعطاء إجازة')
            ->modalDescription(fn (array $arguments): string => $this->describeEntry((int) $arguments['entry']))
            ->modalSubmitActionLabel('اعتماد الإجازة')
            ->authorize(fn (): bool => auth()->user()?->can('leave.approve') ?? false)
            ->fillForm(function (array $arguments): array {
                $date = RosterEntry::query()->findOrFail($arguments['entry'])->work_date->toDateString();

                return ['leave_from' => $date, 'leave_to' => $date];
            })
            ->schema(fn (array $arguments): array => [
                ToggleButtons::make('leave_type_id')
                    ->label('نوع الإجازة')
                    ->options(fn (): array => $this->leaveTypeOptions())
                    ->inline()
                    ->live()
                    ->helperText(fn (Get $get): ?string => $this->balanceAfterLeave((int) $arguments['entry'], $get))
                    ->required(),
                Grid::make(['default' => 2])->schema([
                    DatePicker::make('leave_from')->label('من')->native(false)->live()->required(),
                    DatePicker::make('leave_to')->label('إلى')->native(false)->live()->afterOrEqual('leave_from')->required(),
                ]),
                Textarea::make('notes')->label('السبب (اختياري)')->rows(2)->maxLength(1000),
                FileUpload::make('attachments')
                    ->label('المستند (مثل التقرير الطبي)')
                    ->multiple()
                    ->disk('local')
                    ->directory('leave-attachments')
                    ->visibility('private')
                    ->maxSize(5120)
                    ->visible(fn (Get $get): bool => $this->needsAttachment($get('leave_type_id')))
                    ->required(fn (Get $get): bool => $this->needsAttachment($get('leave_type_id'))),
                Textarea::make('reason')
                    ->label('سبب الاستثناء')
                    ->helperText(fn (Get $get): string => implode(' ', $this->leaveWarnings((int) $arguments['entry'], $get)))
                    ->visible(fn (Get $get): bool => $this->leaveWarnings((int) $arguments['entry'], $get) !== [])
                    ->rows(2)
                    ->required()
                    ->maxLength(500),
            ])
            ->action(function (array $arguments, array $data, Action $action): void {
                $entry = RosterEntry::query()->with('employee')->findOrFail($arguments['entry']);
                $type = LeaveType::query()->findOrFail($data['leave_type_id']);

                try {
                    DB::transaction(function () use ($entry, $type, $data): void {
                        $request = app(LeaveRequests::class)->submit(
                            $entry->employee,
                            $type,
                            CarbonImmutable::parse($data['leave_from']),
                            CarbonImmutable::parse($data['leave_to']),
                            filled($data['notes'] ?? null) ? $data['notes'] : 'أُضيفت من جدول النوبات',
                            auth()->user(),
                            collect($data['attachments'] ?? [])
                                ->map(fn (string $path): array => ['path' => $path, 'name' => basename($path)])
                                ->values()
                                ->all(),
                        );

                        app(LeaveRequests::class)->approve($request, auth()->user(), $data['reason'] ?? null);
                    });
                } catch (ValidationException $exception) {
                    $this->notifyRefused('لم تُعتمد الإجازة', $exception);

                    $action->halt();

                    return;
                }

                $this->clearSwapFirst();

                Notification::make()->title('اعتُمدت الإجازة: '.$type->label())->body('ظهرت في الجدول وخُصمت من الرصيد إن كان لها رصيد.')->success()->send();
            });
    }

    public function changeSignAction(): Action
    {
        return Action::make('changeSign')
            ->modalHeading('تغيير النداء')
            ->modalDescription(fn (array $arguments): string => $this->describeEntry((int) $arguments['entry']))
            ->modalSubmitActionLabel('حفظ')
            ->authorize(fn (): bool => auth()->user()?->can('callsigns.manage') ?? false)
            ->schema([
                Select::make('call_sign_id')
                    ->label('النداء')
                    ->options(fn (): array => CallSign::query()->where('is_active', true)->orderBy('sort_order')->pluck('code', 'id')->all())
                    ->required(),
                Textarea::make('reason')->label('سبب التغيير (اختياري)')->maxLength(500),
            ])
            ->action(function (array $arguments, array $data, Action $action): void {
                try {
                    $this->refuseUnlessOpen();

                    DB::transaction(fn (): RosterEntry => app(CallSigns::class)->setManual(
                        $this->swapTarget(RosterEntry::query()->findOrFail($arguments['entry'])),
                        CallSign::query()->findOrFail($data['call_sign_id']),
                        auth()->user(),
                        $data['reason'] ?? null,
                    ));
                } catch (ValidationException $exception) {
                    $this->notifyRefused('لم يُحفظ النداء', $exception);

                    $action->halt();

                    return;
                }

                $this->clearSwapFirst();

                Notification::make()->title('تم تغيير النداء')->success()->send();
            });
    }

    /** Finds someone for the shift the picked person is away from, and puts them on it. */
    public function suggestCoverAction(): Action
    {
        return Action::make('suggestCover')
            ->modalHeading('اختيار بديل')
            ->modalDescription(fn (array $arguments): string => $this->describeEntry((int) $arguments['entry']))
            ->modalSubmitActionLabel('تعيين البديل')
            ->fillForm(fn (array $arguments): array => [
                'shift_type_id' => RosterEntry::query()->whereKey($arguments['entry'])->value('shift_type_id'),
            ])
            ->schema(fn (array $arguments): array => [
                Select::make('shift_type_id')
                    ->label('النوبة التي تحتاج تغطية')
                    ->options(fn (): array => ShiftType::query()->where('is_active', true)->orderBy('starts_at')->pluck('name', 'id')->all())
                    ->required(),
                Select::make('candidate_id')
                    ->label('البديل')
                    ->options(fn (): array => $this->candidateOptions((int) $arguments['entry']))
                    ->searchable()
                    ->required()
                    ->helperText('يظهر من هو على نوبة نهار أو أول ليل أو في إجازة في هذا اليوم، ولم يعمل آخر ليل في اليوم السابق.'),
                Textarea::make('reason')
                    ->label('سبب التجاوز (يُطلب عند وجود تحذير)')
                    ->maxLength(500),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    $this->moveEntry((int) $data['candidate_id'], (int) $data['shift_type_id'], null, $data['reason'] ?? null);
                } catch (ValidationException $exception) {
                    $this->notifyRefused('لم يُعيَّن البديل', $exception);

                    $action->halt();

                    return;
                }

                $this->clearSwapFirst();
            });
    }

    /** @return array<int, string> The leave types this user can approve on the spot. */
    public function leaveTypeOptions(): array
    {
        return LeaveType::query()
            ->where('is_active', true)
            ->where('unit', '!=', 'hours')
            ->orderBy('name')
            ->get()
            ->filter(fn (LeaveType $type): bool => $type->canBeDecidedBy(auth()->user()))
            ->mapWithKeys(fn (LeaveType $type): array => [$type->getKey() => $type->name])
            ->all();
    }

    /** Puts the entries of the last swap or move back exactly as they were. */
    public function undoLastSwap(): void
    {
        if ($this->lastSwap === null || $this->swapRefusal() !== null) {
            return;
        }

        $swap = $this->lastSwap;
        $this->lastSwap = null;

        try {
            $swap['signs'] ?? false
                ? app(CallSigns::class)->swap(...array_map(
                    fn (array $entry): RosterEntry => RosterEntry::query()->findOrFail($entry['id']),
                    $swap['entries'],
                ))
                : app(RosterEditor::class)->restore($swap['entries'], $swap['reason']);
        } catch (ValidationException $exception) {
            $this->notifyRefused('لم يتم التراجع', $exception);

            return;
        }

        $this->afterUndo();
    }

    public function dismissLastSwap(): void
    {
        $this->lastSwap = null;
    }

    public function clearSwapFirst(): void
    {
        $this->swapFirst = null;
        $this->swapsSign = false;
    }

    /**
     * The picked person for the panel, with the places they can move to on that day.
     *
     * @return array{id: int, name: string, group: string, state: string, kind: string, date: string, day: string, targets: list<array{label: string, kind: string, shift: ?int, off: ?string}>, can_leave: bool, can_sign: bool, can_cover: bool}|null
     */
    public function picked(): ?array
    {
        $entry = $this->swapFirst === null ? null : RosterEntry::query()->find($this->swapFirst);

        if ($entry === null) {
            return null;
        }

        $entry = $this->entryWithLeave($entry->getKey());
        $targets = ShiftType::query()->where('is_active', true)->orderBy('starts_at')->get()
            ->map(fn (ShiftType $shift): array => ['label' => $shift->name, 'kind' => $shift->code, 'shift' => $shift->getKey(), 'off' => null])
            ->concat(array_map(
                fn (string $label): array => ['label' => $label, 'kind' => RosterEntry::STATUS_OFF, 'shift' => null, 'off' => $label],
                [RosterEntry::REST, RosterEntry::CYCLE_DAY_OFF],
            ))
            ->reject(fn (array $target): bool => $target['shift'] === null
                ? $entry->stateKey() === RosterEntry::STATUS_OFF && $entry->stateLabel() === $target['off']
                : $entry->isOnShift() && (int) $entry->shift_type_id === $target['shift'])
            ->values()
            ->all();

        return [
            'id' => $entry->getKey(),
            'name' => $entry->employee->full_name,
            'group' => $entry->version->roster->group->letter(),
            'state' => $entry->stateLabel(),
            'kind' => $entry->stateKey(),
            'date' => $entry->work_date->toDateString(),
            'day' => CarbonImmutable::instance($entry->work_date)->locale('ar')->translatedFormat('l').' '.$entry->work_date->format('j/n'),
            'targets' => $targets,
            'can_leave' => ! $entry->isOnLeave() && (auth()->user()?->can('leave.approve') ?? false),
            'can_sign' => $entry->isOnShift() && (auth()->user()?->can('callsigns.manage') ?? false),
            'can_cover' => $entry->shift_type_id !== null && ! $entry->isOnShift(),
        ];
    }

    /** @throws ValidationException */
    private function swapEntries(int $first, int $second, ?string $reason = null): void
    {
        $this->refuseUnlessOpen();

        // One transaction, so a refused swap also takes back a draft that was started for it.
        $this->lastSwap = DB::transaction(function () use ($first, $second, $reason): ?array {
            $editor = app(RosterEditor::class);
            $endsLeave = $this->entryWithLeave($first)->isOnLeave() || $this->entryWithLeave($second)->isOnLeave();
            $entries = array_map(
                fn (int $id): RosterEntry => $this->swapTarget(RosterEntry::query()->findOrFail($id)),
                [$first, $second],
            );

            $undo = [
                'entries' => array_map($editor->snapshot(...), $entries),
                'reason' => $reason,
                'title' => 'تم التبديل',
                'label' => implode('  ↔  ', array_map(
                    fn (RosterEntry $entry): string => $entry->employee->full_name.' ('.$entry->work_date->format('j/n').')',
                    $entries,
                )),
            ];

            $editor->swap($entries[0], $entries[1], $reason);

            // A cancelled leave gave its balance back, and putting the shifts back would not approve it again.
            return $endsLeave ? null : [...$undo, 'note' => $this->compensationNote($entries)];
        });
    }

    /** Gives each of two people the other one's call sign. It is undone like any other swap. */
    private function swapSigns(int $first, int $second): void
    {
        try {
            $this->refuseUnlessOpen();

            // One transaction, so a refused swap also takes back a draft that was started for it.
            $this->lastSwap = DB::transaction(function () use ($first, $second): array {
                if ($this->entryWithLeave($first)->isOnLeave() || $this->entryWithLeave($second)->isOnLeave()) {
                    throw ValidationException::withMessages(['call_sign' => 'أحد الموظفين في إجازة، فليس له نداء في هذا اليوم.']);
                }

                $entries = array_map(
                    fn (int $id): RosterEntry => $this->swapTarget(RosterEntry::query()->findOrFail($id)),
                    [$first, $second],
                );

                app(CallSigns::class)->swap($entries[0], $entries[1]);

                return [
                    'entries' => array_map(app(RosterEditor::class)->snapshot(...), $entries),
                    'reason' => null,
                    'title' => 'تم تبديل النداء',
                    'label' => implode('  ↔  ', array_map(
                        fn (RosterEntry $entry): string => $entry->employee->full_name.' ('.SheetLayout::callSignLabel($entry->fresh()->callSign?->code).')',
                        $entries,
                    )),
                    'signs' => true,
                ];
            });
        } catch (ValidationException $exception) {
            $this->notifyRefused('لم يتم تبديل النداء', $exception);
        }
    }

    /** @throws ValidationException */
    private function moveEntry(int $entryId, ?int $shiftTypeId, ?string $offLabel, ?string $reason = null): void
    {
        $this->refuseUnlessOpen();

        // One transaction, so a refused move also takes back a draft that was started for it.
        $this->lastSwap = DB::transaction(function () use ($entryId, $shiftTypeId, $offLabel, $reason): ?array {
            $editor = app(RosterEditor::class);
            $shift = $shiftTypeId === null ? null : ShiftType::query()->where('is_active', true)->findOrFail($shiftTypeId);
            $endsLeave = $this->entryWithLeave($entryId)->isOnLeave();
            $entry = $this->swapTarget(RosterEntry::query()->findOrFail($entryId));

            $undo = [
                'entries' => [$editor->snapshot($entry)],
                'reason' => $reason,
                'title' => 'تم النقل',
                'label' => $entry->employee->full_name.' إلى '.($shift->name ?? $offLabel).' ('.$entry->work_date->format('j/n').')',
            ];

            $editor->setShift($entry, $shift, $reason, $offLabel);

            return $endsLeave ? null : [...$undo, 'note' => $this->compensationNote([$entry])];
        });
    }

    /**
     * Who among those just moved lost a day off that the approval will make up for, or null when nobody did.
     *
     * @param  list<RosterEntry>  $entries
     */
    private function compensationNote(array $entries): ?string
    {
        $names = app(CompensatoryDays::class)->due(collect($entries))->map(fn (RosterEntry $entry): string => $entry->employee->full_name);

        return $names->isEmpty() ? null : 'تُحتسب إجازة تعويضية عند الاعتماد: '.$names->unique()->implode('، ');
    }

    /** What the leave in the window leaves of the balance of its type. */
    private function balanceAfterLeave(int $entryId, Get $get): ?string
    {
        $leave = $this->leaveInWindow($entryId, $get);
        $type = LeaveType::query()->find($get('leave_type_id'));

        if ($leave === null || $type === null) {
            return null;
        }

        if (! $type->has_balance) {
            return 'لا رصيد لهذا النوع، فلا يُخصم شيء.';
        }

        $balance = app(LeaveLedger::class)->balance($leave->employee, $type);
        $days = app(LeaveRequests::class)->workingDays(
            $leave->employee,
            CarbonImmutable::instance($leave->starts_on),
            CarbonImmutable::instance($leave->ends_on),
        );
        $say = fn (int $count): string => match (true) {
            $count === 0 => '0',
            $count < 0 => 'ناقص '.ArabicCount::days(-$count),
            default => ArabicCount::days($count),
        };

        return "الرصيد الآن: {$say($balance)}، وبعد هذه الإجازة: {$say($balance - $days)}.";
    }

    /** @return list<string> What stands against the leave in the window, for which it needs a reason. */
    private function leaveWarnings(int $entryId, Get $get): array
    {
        $leave = $this->leaveInWindow($entryId, $get);

        return $leave === null ? [] : array_column(app(LeaveAvailability::class)->warnings($leave), 'message');
    }

    /** The leave as the window has it now, not saved, or null while its dates do not make one. */
    private function leaveInWindow(int $entryId, Get $get): ?LeaveRequest
    {
        if (blank($get('leave_from')) || blank($get('leave_to')) || CarbonImmutable::parse($get('leave_to'))->lt(CarbonImmutable::parse($get('leave_from')))) {
            return null;
        }

        $leave = new LeaveRequest(['starts_on' => $get('leave_from'), 'ends_on' => $get('leave_to')]);

        return $leave->setRelation('employee', RosterEntry::query()->with('employee')->findOrFail($entryId)->employee);
    }

    /** Whether the page is locked now. Says why when it is. */
    private function refuseWhenLocked(): bool
    {
        $refusal = $this->swapRefusal();

        if ($refusal === null) {
            return false;
        }

        Notification::make()->title('لا يمكن التعديل الآن')->body($refusal)->warning()->send();

        return true;
    }

    /** @throws ValidationException */
    private function refuseUnlessOpen(): void
    {
        $refusal = $this->swapRefusal();

        if ($refusal !== null) {
            throw ValidationException::withMessages(['version' => $refusal]);
        }
    }

    /** Ending a leave, an absence or a cover is never done by a tap alone. */
    private function needsConfirmation(RosterEntry $entry): bool
    {
        return $entry->isOnLeave() || ! in_array($entry->status, [RosterEntry::STATUS_SCHEDULED, RosterEntry::STATUS_OFF], true);
    }

    /**
     * @param  list<int>  $entryIds
     * @return list<Placeholder|Textarea>
     */
    private function confirmationFields(array $entryIds): array
    {
        $leaves = array_filter(array_map(fn (int $id): ?LeaveRequest => $this->entryWithLeave($id)->leaveTaken(), $entryIds));

        return [
            Placeholder::make('leave')
                ->label('تنبيه')
                ->content(implode(' ', array_map(
                    fn (LeaveRequest $leave): string => sprintf(
                        'إن أصبح %s على نوبة تُلغى إجازته كاملة (%s من %s إلى %s) ويعود رصيدها، ولا يمكن التراجع عن ذلك.',
                        $leave->employee->full_name,
                        $leave->leaveType->label(),
                        $leave->starts_on->format('j/n'),
                        $leave->ends_on->format('j/n'),
                    ),
                    $leaves,
                )))
                ->visible($leaves !== []),
            Textarea::make('reason')
                ->label('السبب (يُطلب عند وجود تحذير)')
                ->maxLength(500),
        ];
    }

    /** An entry with the leave that covers its day, as the schedule shows it. */
    private function entryWithLeave(int $entryId): RosterEntry
    {
        $entry = RosterEntry::query()->with(['employee', 'shiftType', 'version.roster.group'])->findOrFail($entryId);

        return app(Schedule::class)->withLeave($entry);
    }

    /** A shift as the windows name it: the employee, the state and the day. */
    private function describeEntry(int $entryId): string
    {
        $entry = $this->entryWithLeave($entryId);

        return $entry->employee->full_name.' ('.($entry->status === RosterEntry::STATUS_COVER ? 'تغطية ' : '').$entry->stateLabel()
            .'، '.CarbonImmutable::instance($entry->work_date)->locale('ar')->translatedFormat('l').' '.$entry->work_date->format('j/n').')';
    }

    /** @return array<int, string> Who can take the entry's shift, each with what they are on that day. */
    private function candidateOptions(int $entryId): array
    {
        $entry = RosterEntry::query()->findOrFail($entryId);
        $day = CarbonImmutable::instance($entry->work_date);

        return app(RosterSuggester::class)
            ->candidates($this->versionsOn($day), $day, $entry->employee_id)
            ->mapWithKeys(fn (RosterEntry $candidate): array => [
                $candidate->getKey() => $candidate->employee->full_name.' — '.app(Schedule::class)->withLeave($candidate)->stateLabel(),
            ])
            ->all();
    }

    private function needsAttachment(mixed $leaveTypeId): bool
    {
        return filled($leaveTypeId) && LeaveType::query()->whereKey($leaveTypeId)->where('requires_attachment', true)->exists();
    }

    private function notifyRefused(string $title, ValidationException $exception): void
    {
        Notification::make()
            ->title($title)
            ->body(collect($exception->errors())->flatten()->implode(' '))
            ->danger()
            ->seconds(10)
            ->send();
    }
}
