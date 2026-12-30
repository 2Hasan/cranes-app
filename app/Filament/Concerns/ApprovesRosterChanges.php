<?php

namespace App\Filament\Concerns;

use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Services\CompensatoryDays;
use App\Services\RosterApprover;
use App\Services\RosterChanges;
use App\Services\RosterChecker;
use App\Services\RosterVersioner;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Approving what was changed on a roster, or dropping it, for every group together. Shared by the roster page and the
 * shared daily sheet, which both edit through {@see EditsRosterEntries}.
 */
trait ApprovesRosterChanges
{
    /** Whether the page was opened for changes with «تعديل». */
    #[Locked]
    public bool $editing = false;

    /** @return Collection<int, RosterVersion> What an approval on this page approves: the newest versions still in draft. */
    abstract public function drafts(): Collection;

    public function approveAction(): Action
    {
        return Action::make('approve')
            ->label(fn (): string => $this->isFirstApproval() ? 'اعتماد الجدول' : 'اعتماد التعديلات')
            ->icon('heroicon-o-check-badge')
            ->visible(fn (): bool => (auth()->user()?->can('rosters.approve') ?? false) && $this->drafts()->isNotEmpty())
            ->modalHeading(fn (): string => $this->isFirstApproval() ? 'اعتماد جدول كل المجموعات' : 'اعتماد التعديلات')
            ->modalContent(fn (): View => view('filament.rosters.approval', [
                ...$this->checked($this->drafts()),
                'changes' => app(RosterChanges::class)->describe($this->waitingChanges()),
                'signs' => app(RosterChanges::class)->signs($this->waitingChanges()),
                'isFirst' => $this->isFirstApproval(),
            ]))
            ->modalSubmitActionLabel('اعتماد')
            ->modalSubmitAction(fn (Action $action): Action|false => $this->checked($this->drafts())['blocks'] === [] ? $action : false)
            ->schema(fn (): array => [
                CheckboxList::make('compensated')
                    ->label('تُضاف إجازة تعويضية')
                    ->helperText('لأن النوبة في يوم راحتهم أو إجازة الشفت. أزل العلامة عمن لا يستحقها، مثل من بدّل يومه باتفاق.')
                    ->options(fn (): array => $this->compensated())
                    ->default(fn (): array => array_keys($this->compensated()))
                    ->visible(fn (): bool => $this->compensated() !== []),
                Textarea::make('reason')
                    ->label('سبب الاعتماد مع وجود التنبيهات')
                    ->visible(fn (): bool => $this->checked($this->drafts())['warnings'] !== [])
                    ->required()
                    ->maxLength(500),
            ])
            ->action(function (array $data, Action $action): void {
                $uncompensated = array_diff(array_keys($this->compensated()), array_map(intval(...), $data['compensated'] ?? []));

                try {
                    app(RosterApprover::class)->approveAll($this->drafts(), auth()->user(), $data['reason'] ?? null, $uncompensated);
                } catch (ValidationException $exception) {
                    $this->notifyRefused('لم يُعتمد الجدول', $exception);

                    $action->halt();

                    return;
                }

                $this->setEditing(false);

                Notification::make()->title('اعتُمد الجدول')->body('ظهر في جدول المشاركة، ووصل إشعار لمن تخصّه النوبات.')->success()->send();
            });
    }

    public function discardChangesAction(): Action
    {
        return Action::make('discardChanges')
            ->label('تجاهل التعديلات')
            ->color('gray')
            ->visible(fn (): bool => (auth()->user()?->can('rosters.manage') ?? false) && $this->waitingChanges()->isNotEmpty())
            ->requiresConfirmation()
            ->modalHeading('تجاهل التعديلات')
            ->modalDescription('تُحذف التعديلات التي لم تُعتمد، ويبقى الجدول المعتمد كما هو.')
            ->modalSubmitActionLabel('تجاهل التعديلات')
            ->action(function (): void {
                DB::transaction(function (): void {
                    foreach ($this->waitingChanges() as $draft) {
                        app(RosterVersioner::class)->discard($draft, auth()->user());
                    }
                });

                $this->setEditing(false);

                Notification::make()->title('أُلغيت التعديلات')->success()->send();
            });
    }

    /** @return array<int, string> Who the approval gives a compensatory day, each with the day off they work on. */
    private function compensated(): array
    {
        return app(CompensatoryDays::class)->dueIn($this->drafts())
            ->mapWithKeys(fn (RosterEntry $entry): array => [$entry->getKey() => sprintf(
                '%s، %s %s (%s)',
                $entry->employee->full_name,
                CarbonImmutable::instance($entry->work_date)->locale('ar')->translatedFormat('l'),
                $entry->work_date->format('j/n'),
                $entry->own_day_off,
            )])
            ->all();
    }

    /** @return Collection<int, RosterVersion> The drafts on top of an approved roster. */
    protected function waitingChanges(): Collection
    {
        return $this->drafts()
            ->filter(fn (RosterVersion $draft): bool => $draft->roster->publishedVersion() !== null)
            ->values();
    }

    protected function setEditing(bool $editing): void
    {
        $this->editing = $editing;
        $this->clearSwapFirst();
        $this->lastSwap = null;
        $this->notePicks = [];
        $this->dropUnchangedDrafts();
    }

    protected function afterUndo(): void
    {
        $this->dropUnchangedDrafts();
    }

    /** A draft started for a change that was taken back holds nothing to approve. */
    private function dropUnchangedDrafts(): void
    {
        foreach ($this->waitingChanges() as $draft) {
            app(RosterVersioner::class)->discardUnchanged($draft);
        }
    }

    private function isFirstApproval(): bool
    {
        return $this->waitingChanges()->isEmpty();
    }

    /**
     * What stands against several versions together, each as a line naming the person or the group and the day.
     *
     * @param  Collection<int, RosterVersion>  $versions
     * @return array{blocks: list<string>, warnings: list<string>}
     */
    private function checked(Collection $versions): array
    {
        $blocks = [];
        $warnings = [];

        foreach ($versions as $version) {
            $checked = app(RosterChecker::class)->describe($version);
            $blocks = [...$blocks, ...$checked['blocks']];
            $warnings = [...$warnings, ...$checked['warnings']];
        }

        return ['blocks' => $blocks, 'warnings' => $warnings];
    }
}
