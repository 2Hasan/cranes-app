<?php

namespace App\Filament\Pages;

use App\Enums\AdminNavigation;
use App\Filament\Concerns\ApprovesRosterChanges;
use App\Filament\Concerns\EditsRosterEntries;
use App\Filament\Concerns\WritesDayNotes;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Services\DailySheet;
use App\Services\DailySheetPdf;
use App\Services\RosterPeriod;
use App\Services\RosterSelection;
use App\Services\RosterVersioner;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Js;
use Livewire\Attributes\Session;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * The day's sheet, or the week's, built to be shared. What is shared is always the approved schedule. Editing here
 * changes drafts, started from the approved rosters when needed, and they show here once they are approved.
 */
class DailySheetPage extends Page
{
    use ApprovesRosterChanges;
    use EditsRosterEntries;
    use WritesDayNotes;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Rosters;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'جدول اليوم للمشاركة';

    protected static ?string $title = 'جدول اليوم للمشاركة';

    protected string $view = 'filament.pages.daily-sheet';

    /** The first day shown, as Y-m-d; empty means today. */
    #[Url(as: 'day')]
    public string $dayDate = '';

    /** 'day' shows the chosen date; 'week' shows the seven days from it, one sheet under the other. */
    #[Url(as: 'view')]
    public string $mode = 'day';

    /** Whether the sheet also lists those with no shift that day. The picture and the PDF follow it. */
    #[Session]
    public bool $withOff = false;

    public static function canAccess(): bool
    {
        return self::canEdit() || (auth()->user()?->can('employees.view') ?? false);
    }

    public static function canEdit(): bool
    {
        return auth()->user()?->can('rosters.manage') ?? false;
    }

    public function mount(): void
    {
        $this->dayDate = $this->day()->toDateString();
    }

    /** An emptied or unreadable date goes back to today. */
    public function updatedDayDate(): void
    {
        $this->dayDate = $this->day()->toDateString();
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
        return $this->mode === 'week'
            ? $this->day()->format('j/n').' – '.$this->lastDay()->format('j/n/Y')
            : $this->day()->locale('ar')->translatedFormat('l').' '.$this->day()->format('j/n/Y');
    }

    /** The name the picture and the PDF carry: the date, or the first and last day of the week. */
    public function shareLabel(): string
    {
        return $this->mode === 'week'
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
                ->actionJs(fn (): string => 'window.shareSheet('.Js::from('daily-sheet-'.$this->shareLabel()).')'),
            Action::make('pdf')
                ->label('PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->visible(fn (): bool => ! $this->editing)
                ->action(fn () => response()->streamDownload(function (): void {
                    echo $this->mode === 'week'
                        ? app(DailySheetPdf::class)->renderWeek($this->day(), $this->withOff)
                        : app(DailySheetPdf::class)->render($this->day(), $this->withOff);
                }, 'daily-sheet-'.$this->shareLabel().'.pdf', ['Content-Type' => 'application/pdf'])),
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
                ->action(fn () => $this->setEditing(true)),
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
        try {
            return CarbonImmutable::parse($this->dayDate === '' ? 'today' : $this->dayDate)->startOfDay();
        } catch (InvalidFormatException) {
            return CarbonImmutable::today();
        }
    }

    private function lastDay(): CarbonImmutable
    {
        return $this->mode === 'week' ? $this->day()->addDays(6) : $this->day();
    }
}
