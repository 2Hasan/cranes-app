<?php

namespace App\Services;

use App\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * One employee's report as an Arabic PDF in portrait, with the same figures and rows as the screen.
 */
class EmployeeReportPdf
{
    public function __construct(private EmployeeReport $report) {}

    public function render(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $html = View::make('reports.employee-report', [
            'report' => $this->report->build($employee, $from, $to),
            'generatedAt' => now()->format('Y-m-d H:i'),
        ])->render();

        $tempDirectory = storage_path('app/mpdf');

        if (! is_dir($tempDirectory)) {
            mkdir($tempDirectory, 0775, true);
        }

        ini_set('memory_limit', '512M');

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'directionality' => 'rtl',
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'tempDir' => $tempDirectory,
        ]);

        $mpdf->WriteHTML($html);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
