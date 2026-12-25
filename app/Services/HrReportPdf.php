<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * The HR report as an Arabic PDF in landscape, the same rows as the screen and the Excel export.
 */
class HrReportPdf
{
    public function __construct(private HrReport $report) {}

    public function render(CarbonImmutable $from, CarbonImmutable $to): string
    {
        $html = View::make('reports.hr-report', [
            'rows' => $this->report->rows($from, $to),
            'from' => $from->format('j/n/Y'),
            'to' => $to->format('j/n/Y'),
            'generatedAt' => now()->format('j/n/Y H:i'),
        ])->render();

        $tempDirectory = storage_path('app/mpdf');

        if (! is_dir($tempDirectory)) {
            mkdir($tempDirectory, 0775, true);
        }

        ini_set('memory_limit', '512M');

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'directionality' => 'rtl',
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'tempDir' => $tempDirectory,
        ]);

        // A plain HTML footer avoids mPDF's default bordered footer table.
        $mpdf->SetHTMLFooter(
            '<div style="text-align: center; font-size: 8pt; color: #566774;">'
            .'تقرير الموارد البشرية'.'   —   صفحة {PAGENO} من {nbpg}'
            .'</div>'
        );
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
