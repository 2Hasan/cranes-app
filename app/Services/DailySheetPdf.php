<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class DailySheetPdf
{
    private const DAYS_ON_PAGE = 2;

    /** How large the sheets are made, the first that keeps two days on every page. */
    private const SIZES = [1, 0.9, 0.8, 0.7, 0.6];

    public function __construct(private DailySheet $sheet) {}

    /**
     * Renders one day's sheet as an Arabic PDF, sized for sharing. With $withOff it also lists those with no shift.
     */
    public function render(CarbonImmutable $day, bool $withOff = false): string
    {
        return $this->write('reports.daily-sheet', ['sheet' => $this->sheet->build($day), 'withOff' => $withOff])->Output('', Destination::STRING_RETURN);
    }

    /**
     * Renders the days from one day to another as one Arabic PDF, two days to a page. The sheets are made smaller when
     * two of them do not fit, and have a page each when that would leave them too small to read.
     */
    public function renderBetween(CarbonImmutable $from, CarbonImmutable $to, bool $withOff = false): string
    {
        $sheets = $this->sheet->between($from, $to);
        $pages = array_chunk($sheets, self::DAYS_ON_PAGE);

        foreach (self::SIZES as $size) {
            $pdf = $this->write('reports.daily-sheet-days', ['pages' => $pages, 'size' => $size, 'withOff' => $withOff]);

            if ($pdf->page <= count($pages)) {
                return $pdf->Output('', Destination::STRING_RETURN);
            }
        }

        return $this->write('reports.daily-sheet-days', ['pages' => array_chunk($sheets, 1), 'size' => 1, 'withOff' => $withOff])
            ->Output('', Destination::STRING_RETURN);
    }

    /** @param  array<string, mixed>  $data */
    private function write(string $view, array $data): Mpdf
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

        $mpdf->WriteHTML(View::make($view, $data)->render());

        return $mpdf;
    }
}
