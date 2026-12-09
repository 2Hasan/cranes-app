<?php

namespace App\Filament\Pages;

use App\Enums\AdminNavigation;
use App\Services\DailySheet;
use App\Services\DailySheetPdf;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * The day's sheet, built to be shared. Shows the three shifts, leave and cover for the chosen date.
 */
class DailySheetPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Rosters;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'جدول اليوم للمشاركة';

    protected static ?string $title = 'جدول اليوم للمشاركة';

    protected string $view = 'filament.pages.daily-sheet';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (auth()->user()?->can('rosters.manage') ?? false) || (auth()->user()?->can('employees.view') ?? false);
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
     * @return array<string, mixed>
     */
    public function sheetData(): array
    {
        return app(DailySheet::class)->build($this->day());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pdf')
                ->label('تصدير PDF')
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn () => response()->streamDownload(function (): void {
                    echo app(DailySheetPdf::class)->render($this->day());
                }, 'daily-sheet-'.$this->day()->toDateString().'.pdf', ['Content-Type' => 'application/pdf'])),
        ];
    }

    private function day(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->data['date'] ?? now()->toDateString());
    }
}
