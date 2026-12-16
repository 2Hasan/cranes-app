<?php

namespace App\Services;

use App\Models\RosterVersion;
use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class RosterReportPdf
{
    public function __construct(private RosterGrid $grid) {}

    /**
     * Renders a roster as an Arabic PDF, in the same style as the other reports: one version, or with $shownVersions
     * every group's.
     *
     * @param  array<string, list<int>>|null  $shownVersions
     */
    public function render(RosterVersion $version, ?array $shownVersions = null): string
    {
        $version->loadMissing('roster.group');

        $html = View::make('reports.roster', [
            'version' => $version,
            'grid' => $this->grid->build($version, $shownVersions),
            'generatedAt' => now()->format('Y-m-d H:i'),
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

        $mpdf->SetHTMLFooter(
            '<div style="text-align: center; font-size: 8pt; color: #566774;">'
            .'جدول النوبات   —   صفحة {PAGENO} من {nbpg}'
            .'</div>'
        );
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
