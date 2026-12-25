<?php

namespace App\Filament\Pages;

use App\Enums\AdminNavigation;
use App\Exports\EmployeeReportExport;
use App\Models\Employee;
use App\Services\EmployeeReport;
use App\Services\EmployeeReportPdf;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Maatwebsite\Excel\Facades\Excel;
use UnitEnum;

/**
 * One employee's report for any period: on screen, printable, and as Excel.
 */
class EmployeeReportPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserCircle;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigation::Reports;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'تقرير الموظف';

    protected static ?string $title = 'تقرير الموظف';

    protected static ?string $slug = 'employee-report';

    protected string $view = 'filament.pages.employee-report';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('reports.view') ?? false;
    }

    public function mount(): void
    {
        $this->data = [
            'employee_id' => null,
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->endOfMonth()->toDateString(),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('employee_id')
                ->label('الموظف')
                ->options(fn (): array => Employee::query()->orderBy('full_name')->pluck('full_name', 'id')->all())
                ->searchable()
                ->live()
                ->required(),
            DatePicker::make('from')->label('من')->native(false)->live()->required(),
            DatePicker::make('to')->label('إلى')->native(false)->live()->required(),
        ])->columns(['default' => 1, 'sm' => 3])->statePath('data');
    }

    /** @return array<string, mixed>|null */
    public function report(): ?array
    {
        $employee = $this->employee();

        return $employee === null ? null : app(EmployeeReport::class)->build($employee, $this->from(), $this->to());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pdf')
                ->label('تحميل PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->visible(fn (): bool => $this->employee() !== null)
                ->action(function () {
                    $pdf = app(EmployeeReportPdf::class)->render($this->employee(), $this->from(), $this->to());

                    return response()->streamDownload(
                        function () use ($pdf): void {
                            echo $pdf;
                        },
                        'employee-report-'.$this->employee()->employee_number.'-'.$this->from()->format('Y-m').'.pdf',
                        ['Content-Type' => 'application/pdf'],
                    );
                }),
            Action::make('excel')
                ->label('تصدير Excel')
                ->color('gray')
                ->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => $this->employee() !== null)
                ->action(fn () => Excel::download(
                    new EmployeeReportExport($this->employee(), $this->from(), $this->to()),
                    'employee-report-'.$this->employee()->employee_number.'-'.$this->from()->format('Y-m').'.xlsx',
                )),
        ];
    }

    private function employee(): ?Employee
    {
        $id = $this->data['employee_id'] ?? null;

        return $id === null ? null : Employee::query()->find($id);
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
