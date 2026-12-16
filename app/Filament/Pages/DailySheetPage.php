<?php

namespace App\Filament\Pages;

use App\Enums\AdminNavigation;
use App\Filament\Concerns\SwapsRosterEntries;
use App\Models\Employee;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Services\DailySheet;
use App\Services\DailySheetPdf;
use App\Services\RosterApprover;
use App\Services\RosterVersioner;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * The day's sheet, or the week's, built to be shared. What is shared is always the published schedule. Editing here
 * changes drafts, started from the published rosters when needed, and publishing approves those drafts.
 */
class DailySheetPage extends Page
{
    use SwapsRosterEntries;

    /** How many of a draft's changes the publish window lists before it only counts them. */
    private const LISTED_CHANGES = 6;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Rosters;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'جدول اليوم للمشاركة';

    protected static ?string $title = 'جدول اليوم للمشاركة';

    protected string $view = 'filament.pages.daily-sheet';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** 'day' shows the chosen date; 'week' shows the seven days from it, one sheet under the other. */
    public string $mode = 'day';

    /** Whether the page shows the drafts and its people can be swapped. */
    #[Locked]
    public bool $editing = false;

    /**
     * The drafts started by editing here, so those left without a change are removed when editing ends.
     *
     * @var list<int>
     */
    #[Locked]
    public array $startedDrafts = [];

    public static function canAccess(): bool
    {
        return self::canEdit() || (auth()->user()?->can('employees.view') ?? false);
    }

    public static function canEdit(): bool
    {
        return auth()->user()?->can('rosters.manage') ?? false;
    }

    public static function canPublish(): bool
    {
        return auth()->user()?->can('rosters.approve') ?? false;
    }

    public function mount(): void
    {
        $this->data = ['date' => now()->toDateString()];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            DatePicker::make('date')
                ->label('التاريخ')
                ->native(false)
                ->live()
                ->required(),
        ])->statePath('data');
    }

    /**
     * The sheets on the page: the chosen day, or the seven days from it in week mode.
     *
     * @return list<array<string, mixed>>
     */
    public function sheets(): array
    {
        return $this->mode === 'week'
            ? app(DailySheet::class)->week($this->day(), $this->editing)
            : [app(DailySheet::class)->build($this->day(), $this->editing)];
    }

    /**
     * The drafts behind the days shown that are not published yet. Only those who edit the schedule are told of them.
     *
     * @return Collection<int, RosterVersion>
     */
    public function drafts(): Collection
    {
        return self::canEdit()
            ? app(DailySheet::class)->drafts($this->day(), $this->lastDay())
            : collect();
    }

    /** Moves the week by the given number of days (7 or -7). */
    public function moveWeek(int $days): void
    {
        $this->data['date'] = $this->day()->addDays($days)->toDateString();
    }

    /** The week's first and last day, as the page shows them. */
    public function weekLabel(): string
    {
        return $this->day()->format('j/n/Y').' – '.$this->lastDay()->format('j/n/Y');
    }

    /** The name the PNG and the PDF carry: the date, or the first and last day of the week. */
    public function shareLabel(): string
    {
        return $this->mode === 'week'
            ? $this->day()->toDateString().'_'.$this->lastDay()->toDateString()
            : $this->day()->toDateString();
    }

    protected function swapRefusal(): ?string
    {
        return $this->editing && self::canEdit() ? null : 'اضغط «تعديل» أولاً.';
    }

    protected function swapTarget(RosterEntry $entry): RosterEntry
    {
        $startsDraft = $entry->version->roster->latestVersion()->isApproved();
        $target = app(RosterVersioner::class)->draftEntry($entry, auth()->user(), 'تعديل من جدول اليوم للمشاركة');

        if ($startsDraft) {
            $this->startedDrafts[] = $target->roster_version_id;
        }

        return $target;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('edit')
                ->label('تعديل')
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->visible(fn (): bool => ! $this->editing && self::canEdit())
                ->action(fn () => $this->setEditing(true)),
            Action::make('publish')
                ->label('نشر التعديلات')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->visible(fn (): bool => $this->editing && self::canPublish() && $this->drafts()->isNotEmpty())
                ->modalHeading('نشر التعديلات')
                ->modalDescription('تُعتمد الجداول المختارة كاملة، وتظهر في جدول المشاركة ويصل إشعار لأعضائها. إذا بدّلت شخصين من مجموعتين، انشر جدول المجموعتين معاً.')
                ->modalSubmitActionLabel('نشر')
                ->schema([
                    CheckboxList::make('versions')
                        ->label('الجداول')
                        ->options(fn (): array => $this->drafts()->mapWithKeys(fn (RosterVersion $draft): array => [
                            $draft->getKey() => $draft->roster->group->name.' — من '.$draft->roster->period_start->format('j/n/Y').' إلى '.$draft->roster->period_end->format('j/n/Y'),
                        ])->all())
                        ->descriptions(fn (): array => $this->drafts()->mapWithKeys(fn (RosterVersion $draft): array => [
                            $draft->getKey() => $this->changesOf($draft),
                        ])->all())
                        ->default(fn (): array => $this->drafts()
                            ->filter(fn (RosterVersion $draft): bool => $this->publishedBefore($draft) !== null)
                            ->modelKeys())
                        ->required(),
                    Textarea::make('reason')
                        ->label('السبب (مطلوب عند وجود تحذيرات)')
                        ->maxLength(500),
                ])
                ->action(function (array $data, Action $action): void {
                    $drafts = $this->drafts()->whereIn('id', array_map(intval(...), $data['versions']));

                    try {
                        app(RosterApprover::class)->approveAll($drafts, auth()->user(), $data['reason'] ?? null);
                    } catch (ValidationException $exception) {
                        $this->notifyRefused('لم تُنشر التعديلات', $exception);

                        $action->halt();

                        return;
                    }

                    $this->setEditing(false);

                    Notification::make()->title('نُشرت التعديلات')->success()->send();
                }),
            Action::make('stopEditing')
                ->label('إنهاء التعديل')
                ->color('gray')
                ->visible(fn (): bool => $this->editing)
                ->action(function (): void {
                    RosterVersion::query()->whereKey($this->startedDrafts)->get()
                        ->each(fn (RosterVersion $draft) => app(RosterVersioner::class)->discardUnchanged($draft));

                    $this->setEditing(false);
                }),
            Action::make('pdf')
                ->label('تصدير PDF')
                ->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => ! $this->editing)
                ->action(fn () => response()->streamDownload(function (): void {
                    echo $this->mode === 'week'
                        ? app(DailySheetPdf::class)->renderWeek($this->day())
                        : app(DailySheetPdf::class)->render($this->day());
                }, 'daily-sheet-'.$this->shareLabel().'.pdf', ['Content-Type' => 'application/pdf'])),
        ];
    }

    private function setEditing(bool $editing): void
    {
        $this->editing = $editing;
        $this->swapFirst = null;
        $this->lastSwap = null;
        $this->startedDrafts = [];
    }

    /** The version of the draft's roster that is shared now, or null when it was never published. */
    private function publishedBefore(RosterVersion $draft): ?RosterVersion
    {
        return $draft->roster->versions()
            ->where('status', RosterVersion::STATUS_APPROVED)
            ->orderByDesc('version_no')
            ->first();
    }

    /** What publishing a draft changes, in one line for the publish window. */
    private function changesOf(RosterVersion $draft): string
    {
        $published = $this->publishedBefore($draft);

        if ($published === null) {
            return 'جدول لم يُنشر من قبل.';
        }

        $changes = collect(app(RosterVersioner::class)->diff($published, $draft));

        if ($changes->isEmpty()) {
            return 'لا فرق عن الجدول المنشور.';
        }

        $names = Employee::withTrashed()->whereKey($changes->pluck('employee_id'))->pluck('full_name', 'id');
        $states = ShiftType::query()->pluck('name', 'id')
            ->mapWithKeys(fn (string $name, int $id): array => ['shift:'.$id => $name])
            ->merge(['off:off' => 'راحة', 'off:leave' => 'إجازة', 'off:absent' => 'غياب'])
            ->merge(RosterVersioner::namedOffLabels($changes->all()));

        $listed = $changes->take(self::LISTED_CHANGES)->map(fn (array $change): string => sprintf(
            '%s %s: من %s إلى %s',
            $names[$change['employee_id']] ?? '',
            CarbonImmutable::parse($change['date'])->format('j/n'),
            $states[$change['before']] ?? 'لا شيء',
            $states[$change['after']] ?? 'لا شيء',
        ))->implode('، ');

        $rest = $changes->count() - self::LISTED_CHANGES;

        return $rest > 0 ? $listed.'، و'.$rest.' غيرها.' : $listed.'.';
    }

    private function day(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->data['date'] ?? now()->toDateString());
    }

    private function lastDay(): CarbonImmutable
    {
        return $this->mode === 'week' ? $this->day()->addDays(6) : $this->day();
    }
}
