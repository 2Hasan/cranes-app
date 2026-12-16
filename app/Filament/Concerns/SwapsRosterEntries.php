<?php

namespace App\Filament\Concerns;

use App\Models\RosterEntry;
use App\Services\RosterEditor;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Swapping two people by tapping one and then the other. Shared by the roster page and the shared daily sheet.
 */
trait SwapsRosterEntries
{
    /** The first person picked, waiting for a second to swap with; null when none is picked. */
    #[Locked]
    public ?int $swapFirst = null;

    /**
     * The last swap made and not yet undone: the two entries as they were, the reason given, and its text for the bar.
     *
     * @var array{entries: list<array<string, mixed>>, reason: ?string, label: string}|null
     */
    #[Locked]
    public ?array $lastSwap = null;

    /** Why the shifts on the page cannot be swapped now, or null when they can. */
    abstract protected function swapRefusal(): ?string;

    /** The entry a swap writes to when this one is picked. */
    protected function swapTarget(RosterEntry $entry): RosterEntry
    {
        return $entry;
    }

    /**
     * The first tap picks a person and the second tap swaps the two. A swap that needs nothing confirmed is made at
     * once and can be undone. One that ends a leave, an absence or a cover, or breaks a warning rule, asks first.
     */
    public function clickCell(int $entryId): void
    {
        $refusal = $this->swapRefusal();

        if ($refusal !== null) {
            Notification::make()->title('لا يمكن التعديل الآن')->body($refusal)->warning()->send();

            return;
        }

        $this->lastSwap = null;

        if ($this->swapFirst === null || $this->swapFirst === $entryId) {
            $this->swapFirst = $this->swapFirst === null ? $entryId : null;

            return;
        }

        $pair = ['first' => $this->swapFirst, 'second' => $entryId];
        $this->swapFirst = null;

        $first = RosterEntry::query()->findOrFail($pair['first']);
        $second = RosterEntry::query()->findOrFail($pair['second']);

        if ($first->status === $second->status && $first->shift_type_id === $second->shift_type_id) {
            Notification::make()->title('الاثنان على نفس النوبة')->body('اختر شخصين على نوبتين مختلفتين.')->warning()->send();

            return;
        }

        $ordinary = [RosterEntry::STATUS_SCHEDULED, RosterEntry::STATUS_OFF];

        if (! in_array($first->status, $ordinary, true) || ! in_array($second->status, $ordinary, true)) {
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
                Placeholder::make('leave')
                    ->label('تنبيه')
                    ->content('الإجازة المعتمدة تُلغى كاملة ويعود رصيدها، ولا يرجعها زر التراجع.')
                    ->visible(fn (): bool => RosterEntry::query()
                        ->whereKey([(int) $arguments['first'], (int) $arguments['second']])
                        ->where('status', RosterEntry::STATUS_LEAVE)
                        ->exists()),
                Textarea::make('reason')
                    ->label('سبب التبديل (يُطلب عند وجود تحذير)')
                    ->maxLength(500),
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

    /** Puts the two entries of the last swap back exactly as they were. */
    public function undoLastSwap(): void
    {
        if ($this->lastSwap === null || $this->swapRefusal() !== null) {
            return;
        }

        $swap = $this->lastSwap;
        $this->lastSwap = null;

        try {
            app(RosterEditor::class)->restore($swap['entries'], $swap['reason']);
        } catch (ValidationException $exception) {
            $this->notifyRefused('لم يُتراجع عن التبديل', $exception);
        }
    }

    public function dismissLastSwap(): void
    {
        $this->lastSwap = null;
    }

    public function clearSwapFirst(): void
    {
        $this->swapFirst = null;
    }

    /** The person waiting for a swap partner, described for the bar; empty when none is picked. */
    public function swapFirstLabel(): string
    {
        return $this->swapFirst === null ? '' : $this->describeEntry($this->swapFirst);
    }

    /** @throws ValidationException */
    private function swapEntries(int $first, int $second, ?string $reason = null): void
    {
        $refusal = $this->swapRefusal();

        if ($refusal !== null) {
            throw ValidationException::withMessages(['version' => $refusal]);
        }

        // One transaction, so a refused swap also takes back a draft that was started for it.
        $this->lastSwap = DB::transaction(function () use ($first, $second, $reason): ?array {
            $editor = app(RosterEditor::class);
            $entries = array_map(
                fn (int $id): RosterEntry => $this->swapTarget(RosterEntry::query()->findOrFail($id)),
                [$first, $second],
            );

            $undo = [
                'entries' => array_map($editor->snapshot(...), $entries),
                'reason' => $reason,
                'label' => implode('  ↔  ', array_map(
                    fn (RosterEntry $entry): string => $entry->employee->full_name.' ('.$entry->work_date->format('Y-m-d').')',
                    $entries,
                )),
            ];
            $endsLeave = collect($entries)->contains('status', RosterEntry::STATUS_LEAVE);

            $editor->swap($entries[0], $entries[1], $reason);

            // A cancelled leave gave its balance back, and putting the shifts back would not approve it again.
            return $endsLeave ? null : $undo;
        });
    }

    /** A shift as the swap screens name it: the employee, the state and the day. */
    private function describeEntry(int $entryId): string
    {
        $entry = RosterEntry::query()->with(['employee', 'shiftType'])->findOrFail($entryId);

        $state = match ($entry->status) {
            RosterEntry::STATUS_LEAVE => 'إجازة',
            RosterEntry::STATUS_ABSENT => 'غياب',
            RosterEntry::STATUS_COVER => 'تغطية '.$entry->shiftType?->name,
            default => $entry->shiftType->name ?? 'راحة',
        };

        return $entry->employee->full_name.' ('.$state.' يوم '.$entry->work_date->format('Y-m-d').')';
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
