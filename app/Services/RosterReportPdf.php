<?php

namespace App\Services;

use App\Models\Roster;
use App\Models\RosterVersion;
use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class RosterReportPdf
{
    public function __construct(
        private RosterGrid $grid,
        private RosterSelection $selection,
    ) {}

    /** The whole period of all the groups as an Arabic PDF, in the same style as the other reports. */
    public function render(Roster $roster): string
    {
        $versionIds = $this->selection->period($roster);

        $html = View::make('reports.roster', [
            'roster' => $roster,
            'grid' => $this->grid->build($versionIds),
            'approved' => RosterVersion::query()
                ->whereKey(array_unique(array_merge(...array_values($versionIds))))
                ->where('status', '!=', RosterVersion::STATUS_APPROVED)
                ->doesntExist(),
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
            'margin_left' => 8,
            'margin_right' => 8,
            'margin_top' => 10,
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
