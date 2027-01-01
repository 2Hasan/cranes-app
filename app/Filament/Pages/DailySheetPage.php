<?php

namespace App\Filament\Pages;

use App\Enums\AdminNavigation;
use App\Filament\Concerns\ApprovesRosterChanges;
use App\Filament\Concerns\EditsRosterEntries;
use App\Filament\Concerns\GivesOwedLeave;
use App\Filament\Concerns\WritesDayNotes;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Services\DailySheet;
use App\Services\DailySheetPdf;
use App\Services\DutySheet;
use App\Services\DutySheetPdf;
use App\Services\RosterPeriod;
use App\Services\RosterSelection;
use App\Services\RosterVersioner;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Js;
use Livewire\Attributes\Session;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * The sheet of a day, a week or the days between two dates, built to be shared, as the roster or as the duties of those
 * on it. What is shared is always the approved schedule. Editing here changes drafts, started from the approved rosters when needed, and they show here once they are approved.
 */
class DailySheetPage extends Page
{
    use ApprovesRosterChanges;
    use EditsRosterEntries;
    use GivesOwedLeave;
    use WritesDayNotes;

    /** The most days a chosen range holds. */
    private const MOST_DAYS = 31;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Rosters;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'جدول اليوم للمشاركة';

    protected static ?string $title = 'جدول اليوم للمشاركة';

    protected string $view = 'filament.pages.daily-sheet';

    /** The first day shown, as Y-m-d; empty means today. */
    #[Url(as: 'day')]
    public string $dayDate = '';

    /** The last day of a chosen range, as Y-m-d. The other ways to show the sheet do not use it. */
    #[Url(as: 'to')]
    public string $lastDate = '';

    /** 'day' shows the chosen date, 'week' the seven days from it and 'range' those up to the last date, one sheet under the other. */
    #[Url(as: 'view')]
    public string $mode = 'day';

    /** 'schedule' shows the roster and 'duties' the duties sheet, with phones and streets. The picture and the PDF follow it. */
    #[Url]
    public string $show = 'schedule';

    /** Whether the sheet also lists those with no shift that day. The picture and the PDF follow it. */
    #[Session]
    public bool $withOff = false;

    /** Whether the sheet also lists those on leave. The picture and the PDF follow it, and editing always shows them. */
    #[Session]
    public bool $withLeave = true;

    public static function canAccess(): bool
    {
        return self::canEdit() || (auth()->user()?->can('employees.view') ?? false);
    }

    public static function canEdit(): bool
    {
        return auth()->user()?->can('rosters.manage') ?? false;
    }

    /** The duties sheet prints phones and usernames, so it is for those who may see the employees. */
    public static function canSeeDuties(): bool
    {
        return auth()->user()?->can('employees.view') ?? false;
    }

    public function showsDuties(): bool
    {
        return $this->show === 'duties' && ! $this->editing && self::canSeeDuties();
    }

    public function mount(): void
    {
        $this->dayDate = $this->day()->toDateString();
        $this->lastDate = $this->mode === 'range' ? $this->lastDay()->toDateString() : '';
    }

    /** A range starts on the days that were on show. */
    public function updatingMode(string $mode): void
    {
        $this->lastDate = $mode === 'range' ? $this->lastDay()->toDateString() : '';
    }

    /** An emptied or unreadable date goes back to today. The last day of a range follows its first one. */
    public function updatedDayDate(): void
    {
        $this->dayDate = $this->day()->toDateString();

        if ($this->mode === 'range') {
            $this->warnOfLongRange();
            $this->lastDate = $this->lastDay()->toDateString();
        }
    }

    /** The first day of a range follows its last one. */
    public function updatedLastDate(): void
    {
        $this->warnOfLongRange();

        $last = $this->read($this->lastDate) ?? $this->day();
        $this->dayDate = $this->day()->min($last)->max($last->subDays(self::MOST_DAYS - 1))->toDateString();
        $this->lastDate = $last->toDateString();
    }

    /**
     * The sheet of each day on show.
     *
     * @return list<array<string, mixed>>
     */
    public function sheets(): array
    {
        return app(DailySheet::class)->between($this->day(), $this->lastDay(), $this->editing, $this->withLeave);
    }

    /**
     * The duties of each day on show.
     *
     * @return list<array<string, mixed>>
     */
    public function duties(): array
    {
        return app(DutySheet::class)->between($this->day(), $this->lastDay());
    }

    /**
     * What an approval here approves: the drafts of every group in the periods shown, so a roster is never left with
     * some of its groups approved. Only those who edit the schedule are told of them.
     *
     * @return Collection<int, RosterVersion>
     */
    public function drafts(): Collection
    {
        if (! self::canEdit()) {
            return collect();
        }

        return app(DailySheet::class)->drafts($this->day(), $this->lastDay())
            ->map(fn (RosterVersion $draft): Roster => $draft->roster)
            ->unique(fn (Roster $roster): string => $roster->period_start->toDateString().'|'.$roster->period_end->toDateString())
            ->flatMap(fn (Roster $roster): Collection => (new RosterPeriod($roster))->drafts())
            ->values();
    }

    public function moveDays(int $days): void
    {
        $this->dayDate = $this->day()->addDays($days)->toDateString();
    }

    public function goToday(): void
    {
        $this->dayDate = CarbonImmutable::today()->toDateString();
    }

    /** The days shown, in words. */
    public function dayLabel(): string
    {
        return $this->day()->lt($this->lastDay())
            ? $this->day()->format('j/n').' – '.$this->lastDay()->format('j/n/Y')
            : $this->day()->locale('ar')->translatedFormat('l').' '.$this->day()->format('j/n/Y');
    }

    /** The name the pictures and the PDF carry. */
    public function shareName(): string
    {
        return match (true) {
            ! $this->showsDuties() => 'daily-sheet-'.$this->shareLabel(),
            $this->day()->lt($this->lastDay()) => 'واجب الرافعات '.$this->shareLabel(),
            default => 'واجب الرافعات يوم '.$this->day()->locale('ar')->translatedFormat('l').' '.$this->shareLabel(),
        };
    }

    /** The date in the name, or the first and last day. */
    public function shareLabel(): string
    {
        return $this->day()->lt($this->lastDay())
            ? $this->day()->toDateString().'_'.$this->lastDay()->toDateString()
            : $this->day()->toDateString();
    }

    protected function swapRefusal(): ?string
    {
        return match (true) {
            ! self::canEdit() => 'ليست لديك صلاحية تعديل الجدول.',
            ! $this->editing => 'اضغط «تعديل» أولاً.',
            default => null,
        };
    }

    protected function swapTarget(RosterEntry $entry): RosterEntry
    {
        return app(RosterVersioner::class)->draftEntry($entry, auth()->user(), 'تعديل من جدول اليوم للمشاركة');
    }

    /** @return list<int> */
    protected function versionsOn(CarbonImmutable $day): array
    {
        return app(RosterSelection::class)->newest($day, $day)[$day->toDateString()];
    }

    protected function noteDay(): CarbonImmutable
    {
        return $this->day();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('share')
                ->label('مشاركة الصورة')
                ->icon('heroicon-o-share')
                ->visible(fn (): bool => ! $this->editing)
                ->actionJs(fn (): string => 'window.shareSheet('.Js::from($this->shareName()).')'),
            Action::make('pdf')
                ->label('PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->visible(fn (): bool => ! $this->editing)
                ->action(fn () => response()->streamDownload(function (): void {
                    echo match (true) {
                        $this->showsDuties() => app(DutySheetPdf::class)->render($this->day(), $this->lastDay()),
                        $this->day()->lt($this->lastDay()) => app(DailySheetPdf::class)->renderBetween($this->day(), $this->lastDay(), $this->withOff, $this->withLeave),
                        default => app(DailySheetPdf::class)->render($this->day(), $this->withOff, $this->withLeave),
                    };
                }, $this->shareName().'.pdf', ['Content-Type' => 'application/pdf'])),
            Action::make('note')
                ->label('مهمة أو ملاحظة')
                ->icon('heroicon-o-chat-bubble-bottom-center-text')
                ->color('gray')
                ->visible(fn (): bool => ! $this->editing && $this->mode === 'day' && $this->canWriteNotes())
                ->actionJs("\$wire.openNote('writeNote')"),
            Action::make('edit')
                ->label('تعديل')
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->visible(fn (): bool => ! $this->editing && self::canEdit())
                ->action(function (): void {
                    $this->show = 'schedule';
                    $this->setEditing(true);
                }),
            $this->approveAction()->hidden(fn (): bool => ! $this->editing),
            $this->discardChangesAction()->hidden(fn (): bool => ! $this->editing),
            Action::make('stopEditing')
                ->label('إنهاء التعديل')
                ->color('gray')
                ->visible(fn (): bool => $this->editing)
                ->action(fn () => $this->setEditing(false)),
        ];
    }

    private function day(): CarbonImmutable
    {
        return $this->read($this->dayDate) ?? CarbonImmutable::today();
    }

    private function lastDay(): CarbonImmutable
    {
        return match ($this->mode) {
            'week' => $this->day()->addDays(6),
            'range' => ($this->read($this->lastDate) ?? $this->day())->max($this->day())->min($this->day()->addDays(self::MOST_DAYS - 1)),
            default => $this->day(),
        };
    }

    /** The day a date stands for, or null when it is empty or unreadable. */
    private function read(string $date): ?CarbonImmutable
    {
        try {
            return $date === '' ? null : CarbonImmutable::parse($date)->startOfDay();
        } catch (InvalidFormatException) {
            return null;
        }
    }

    private function warnOfLongRange(): void
    {
        if ($this->read($this->lastDate)?->gte($this->day()->addDays(self::MOST_DAYS))) {
            Notification::make()->title('أقصى فترة '.self::MOST_DAYS.' يوماً')->warning()->send();
        }
    }
}
