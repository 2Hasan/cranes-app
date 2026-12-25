<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class DailySheetPdf
{
    public function __construct(private DailySheet $sheet) {}

    /**
     * Renders one day's sheet as an Arabic PDF, sized for sharing. With $withOff it also lists those with no shift.
     */
    public function render(CarbonImmutable $day, bool $withOff = false): string
    {
        return $this->toPdf(View::make('reports.daily-sheet', ['sheet' => $this->sheet->build($day), 'withOff' => $withOff])->render());
    }

    /**
     * Renders the seven days from the given day as one Arabic PDF, one day to a page.
     */
    public function renderWeek(CarbonImmutable $from, bool $withOff = false): string
    {
        return $this->toPdf(View::make('reports.daily-sheet-week', ['sheets' => $this->sheet->week($from), 'withOff' => $withOff])->render());
    }

    private function toPdf(string $html): string
    {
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
