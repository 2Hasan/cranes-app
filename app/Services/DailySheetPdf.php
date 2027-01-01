<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class DailySheetPdf
{
    /** How many days go on each page. One is for days too long to share a page. */
    private const DAYS_ON_PAGE = [2, 1];

    /** How large the sheets are made, the first that keeps the days of every page on it. */
    private const SIZES = [1, 0.9, 0.85, 0.8, 0.7, 0.6];

    /** The most shifts that fit beside each other at the full size with each name on one line, and a little over. */
    private const SHIFTS_ACROSS = 3.55;

    public function __construct(private DailySheet $sheet) {}

    /**
     * Renders one day's sheet as an Arabic PDF, as {@see renderBetween()} does. With $withOff it also lists those with no
     * shift, and without $withLeave it leaves out those on leave.
     */
    public function render(CarbonImmutable $day, bool $withOff = false, bool $withLeave = true): string
    {
        return $this->renderBetween($day, $day, $withOff, $withLeave);
    }

    /**
     * Renders the days from one day to another as one Arabic PDF, two days to a wide page. The sheets are made smaller
     * for the names when there is an extra shift, and when a page does not hold its days. They have a page each when two
     * would be too small to read.
     */
    public function renderBetween(CarbonImmutable $from, CarbonImmutable $to, bool $withOff = false, bool $withLeave = true): string
    {
        $sheets = $this->sheet->between($from, $to, withLeave: $withLeave);
        $shifts = max(1, ...array_map(fn (array $sheet): int => count($sheet['shifts']), $sheets));
        $sizes = array_filter(self::SIZES, fn (float $size): bool => $size * $shifts <= self::SHIFTS_ACROSS) ?: [min(self::SIZES)];

        foreach (self::DAYS_ON_PAGE as $days) {
            $pages = array_chunk($sheets, $days);

            foreach ($sizes as $size) {
                $pdf = $this->write(['pages' => $pages, 'size' => $size, 'withOff' => $withOff]);

                if ($pdf->page <= count($pages)) {
                    break 2;
                }
            }
        }

        return $pdf->Output('', Destination::STRING_RETURN);
    }

    /** @param  array<string, mixed>  $data */
    private function write(array $data): Mpdf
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
            'margin_bottom' => 10,
            'directionality' => 'rtl',
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'tempDir' => $tempDirectory,
        ]);

        $mpdf->WriteHTML(View::make('reports.daily-sheet-days', $data)->render());

        return $mpdf;
    }
}
