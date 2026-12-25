<?php

namespace App\Filament\Concerns;

use App\Models\DayNote;
use App\Models\RosterEntry;
use App\Services\DayNotes;
use App\Services\Schedule;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Livewire\Attributes\Locked;

/**
 * Writing a task or a note under people's names. On a roster that is not open for changes, tapping people picks them
 * for one, as many as needed. While editing, it is for the person picked. Goes with EditsRosterEntries.
 */
trait WritesDayNotes
{
    /** @var list<int> The entries of the people picked for a note, all on one day. */
    #[Locked]
    public array $notePicks = [];

    /** The day a note is for when nobody is picked. */
    abstract protected function noteDay(): CarbonImmutable;

    public function canWriteNotes(): bool
    {
        return auth()->user()?->can('rosters.manage') ?? false;
    }

    /** Picks someone for a note, or takes them out again. Someone on another day starts a new choice. */
    public function pickForNote(int $entryId): void
    {
        if (! $this->canWriteNotes()) {
            return;
        }

        if (in_array($entryId, $this->notePicks, true)) {
            $this->notePicks = array_values(array_diff($this->notePicks, [$entryId]));

            return;
        }

        $date = RosterEntry::query()->findOrFail($entryId)->work_date->toDateString();
        $sameDay = RosterEntry::query()->whereKey($this->notePicks)->whereDate('work_date', $date)->pluck('id')->all();

        $this->notePicks = [...$sameDay, $entryId];
    }

    public function clearNotePicks(): void
    {
        $this->notePicks = [];
    }

    /**
     * Those picked for a note, for the panel.
     *
     * @return array{names: list<string>, day: string, has_note: bool}|null
     */
    public function notePicked(): ?array
    {
        $entries = $this->pickedForNote();

        if ($entries->isEmpty()) {
            return null;
        }

        $day = CarbonImmutable::instance($entries->first()->work_date);

        return [
            'names' => $entries->pluck('employee.full_name')->all(),
            'day' => $day->locale('ar')->translatedFormat('l j/n'),
            'has_note' => app(DayNotes::class)->of($day, $entries->pluck('employee_id')->all())->isNotEmpty(),
        ];
    }

    /** Opens writeNote or removeNote for those picked, or writeNote for the day on the page when nobody is. */
    public function openNote(string $action): void
    {
        if (! in_array($action, ['writeNote', 'removeNote'], true)) {
            return;
        }

        $entries = $this->pickedForNote();

        $this->mountAction($action, [
            'date' => ($entries->first()?->work_date ?? $this->noteDay())->toDateString(),
            'employees' => $entries->pluck('employee_id')->all(),
        ]);
    }

    public function writeNoteAction(): Action
    {
        return Action::make('writeNote')
            ->modalHeading('مهمة أو ملاحظة')
            ->modalDescription(fn (array $arguments): string => CarbonImmutable::parse($arguments['date'])->locale('ar')->translatedFormat('l j/n/Y'))
            ->modalSubmitActionLabel('حفظ')
            ->authorize(fn (): bool => $this->canWriteNotes())
            ->fillForm(function (array $arguments): array {
                $written = app(DayNotes::class)->of(CarbonImmutable::parse($arguments['date']), $arguments['employees'])->unique();

                return [
                    'employee_ids' => $arguments['employees'],
                    'body' => $written->count() === 1 ? $written->first() : null,
                ];
            })
            ->schema(fn (array $arguments): array => [
                Select::make('employee_ids')
                    ->label('الموظفون')
                    ->multiple()
                    ->options(fn (): array => $this->noteOptions(CarbonImmutable::parse($arguments['date'])))
                    ->searchable()
                    ->required(),
                Textarea::make('body')
                    ->label('المهمة أو الملاحظة')
                    ->placeholder('مثال: نقل المطاط من موقع إلى آخر الساعة 1 ظهراً')
                    ->helperText('تظهر تحت اسم كل من تختاره في هذا اليوم، وتحل محل ملاحظته السابقة إن وُجدت.')
                    ->rows(3)
                    ->maxLength(DayNote::MAX_LENGTH)
                    ->required(),
            ])
            ->action(function (array $arguments, array $data): void {
                app(DayNotes::class)->write(
                    CarbonImmutable::parse($arguments['date']),
                    array_values(array_map(intval(...), $data['employee_ids'])),
                    $data['body'],
                    auth()->user(),
                );

                $this->noteDone('حُفظت الملاحظة');
            });
    }

    public function removeNoteAction(): Action
    {
        return Action::make('removeNote')
            ->requiresConfirmation()
            ->modalHeading('حذف الملاحظة')
            ->modalDescription(fn (array $arguments): string => app(DayNotes::class)
                ->of(CarbonImmutable::parse($arguments['date']), $arguments['employees'])
                ->unique()
                ->implode(' / '))
            ->modalSubmitActionLabel('حذف')
            ->authorize(fn (): bool => $this->canWriteNotes())
            ->action(function (array $arguments): void {
                app(DayNotes::class)->remove(CarbonImmutable::parse($arguments['date']), $arguments['employees']);

                $this->noteDone('حُذفت الملاحظة');
            });
    }

    /** @return EloquentCollection<int, RosterEntry> The person picked while editing, or those picked for a note. */
    private function pickedForNote(): EloquentCollection
    {
        return RosterEntry::query()
            ->whereKey($this->swapFirst === null ? $this->notePicks : [$this->swapFirst])
            ->with('employee')
            ->get();
    }

    /** @return array<string, array<int, string>> Everyone on the roster that day, under what they are on. */
    private function noteOptions(CarbonImmutable $day): array
    {
        return app(Schedule::class)->entries([$day->toDateString() => $this->versionsOn($day)])
            ->sortBy([
                fn (RosterEntry $a, RosterEntry $b): int => $b->isOnShift() <=> $a->isOnShift(),
                fn (RosterEntry $a, RosterEntry $b): int => $a->starts_at <=> $b->starts_at,
                fn (RosterEntry $a, RosterEntry $b): int => $a->employee->full_name <=> $b->employee->full_name,
            ])
            ->groupBy(fn (RosterEntry $entry): string => $entry->stateLabel())
            ->map(fn ($entries): array => $entries->pluck('employee.full_name', 'employee_id')->all())
            ->all();
    }

    private function noteDone(string $title): void
    {
        $this->clearNotePicks();
        $this->clearSwapFirst();

        Notification::make()->title($title)->success()->send();
    }
}
