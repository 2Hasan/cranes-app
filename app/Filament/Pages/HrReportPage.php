<?php

namespace App\Filament\Pages;

use App\Enums\AdminNavigation;
use App\Exports\HrReportExport;
use App\Services\HrReport;
use App\Services\HrReportPdf;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Maatwebsite\Excel\Facades\Excel;
use UnitEnum;

/**
 * The HR report for any period, on screen and as Excel.
 */
class HrReportPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Reports;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'تقرير الموارد البشرية';

    protected static ?string $title = 'تقرير الموارد البشرية';

    protected string $view = 'filament.pages.hr-report';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('reports.hr') ?? false;
    }

    public function mount(): void
    {
        $this->data = [
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->endOfMonth()->toDateString(),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            DatePicker::make('from')->label('من')->native(false)->live()->required(),
            DatePicker::make('to')->label('إلى')->native(false)->live()->required(),
        ])->columns(['default' => 1, 'sm' => 2])->statePath('data');
    }

    /** @return list<array<string, string|int|float>> */
    public function reportRows(): array
    {
        return app(HrReport::class)->rows($this->from(), $this->to());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pdf')
                ->label('تصدير PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->action(function () {
                    $pdf = app(HrReportPdf::class)->render($this->from(), $this->to());

                    return response()->streamDownload(
                        function () use ($pdf): void {
                            echo $pdf;
                        },
                        'hr-report-'.$this->from()->toDateString().'.pdf',
                        ['Content-Type' => 'application/pdf'],
                    );
                }),
            Action::make('excel')
                ->label('تصدير Excel')
                ->color('gray')
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn () => Excel::download(
                    new HrReportExport($this->from(), $this->to()),
                    'hr-report-'.$this->from()->toDateString().'.xlsx',
                )),
        ];
    }

    private function from(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->data['from'] ?? now()->startOfMonth()->toDateString());
    }

    private function to(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->data['to'] ?? now()->endOfMonth()->toDateString());
    }
}
