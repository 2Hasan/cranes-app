<?php

namespace App\Services;

use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * A report that is a heading row and plain rows, as an Arabic PDF in landscape.
 */
class TabularReportPdf
{
    /**
     * @param  list<string>  $headings
     * @param  list<list<string|int|float>>  $rows
     */
    public function render(string $title, string $period, array $headings, array $rows): string
    {
        $html = View::make('reports.tabular', [
            'title' => $title,
            'period' => $period,
            'headings' => $headings,
            'rows' => $rows,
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
            .e($title).'   —   صفحة {PAGENO} من {nbpg}'
            .'</div>'
        );
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
