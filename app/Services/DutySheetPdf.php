<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class DutySheetPdf
{
    /** How large the sheets are made, the first that keeps each day on one page. */
    private const SIZES = [1, 0.9, 0.8, 0.7, 0.6];

    public function __construct(private DutySheet $duties) {}

    /**
     * Renders the duties from one day to another as an Arabic PDF, a wide page for each day.
     */
    public function render(CarbonImmutable $from, CarbonImmutable $to): string
    {
        $sheets = $this->duties->between($from, $to);

        foreach (self::SIZES as $size) {
            $pdf = $this->write($sheets, $size);

            if ($pdf->page <= count($sheets)) {
                break;
            }
        }

        return $pdf->Output('', Destination::STRING_RETURN);
    }

    /** @param  list<array<string, mixed>>  $sheets */
    private function write(array $sheets, float $size): Mpdf
    {
        $tempDirectory = storage_path('app/mpdf');

        if (! is_dir($tempDirectory)) {
            mkdir($tempDirectory, 0775, true);
        }

        ini_set('memory_limit', '512M');

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'margin_left' => 10,
            'margin_right' => 10,
            'margin_top' => 10,
            'margin_bottom' => 16,
            'directionality' => 'rtl',
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'tempDir' => $tempDirectory,
        ]);

        $mpdf->SetHTMLFooter(View::make('reports.duty-footer')->render());
        $mpdf->WriteHTML(View::make('reports.duty-sheet-days', ['sheets' => $sheets, 'size' => $size])->render());

        return $mpdf;
    }
}
