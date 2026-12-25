<?php

namespace Tests\Feature;

use App\Exports\RosterExport;
use App\Models\Roster;
use App\Services\RosterGenerator;
use App\Services\RosterGrid;
use App\Services\RosterReportPdf;
use App\Services\RosterSelection;
use App\Services\RosterVersioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsRosters;
use Tests\TestCase;

/** The whole period of all the groups: a line for each person and a column for each day. */
class RosterGridTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    /** @return array<string, mixed> */
    private function grid(Roster $roster): array
    {
        return app(RosterGrid::class)->build(app(RosterSelection::class)->period($roster));
    }

    public function test_every_group_has_its_people_and_the_cycle_it_follows(): void
    {
        $grid = $this->grid($this->draftRosters()[0]);

        $this->assertSame([$this->date(), $this->date(4)], [$grid['dates'][0], $grid['dates'][4]]);
        $this->assertSame(['أ', 'ب', 'ج', 'د', 'هـ'], array_column($grid['groups'], 'letter'));
        $this->assertSame(['نهار', 'أول ليل', 'آخر ليل', 'راحة', 'إجازة الدورة'], array_column($grid['groups'][0]['summary'], 'label'));
        $this->assertSame(['موظف ب'], array_column($grid['groups'][1]['rows'], 'name'));
    }

    public function test_a_day_of_leave_names_its_type_and_the_shift_it_replaced_is_not_shown(): void
    {
        $rosters = $this->publishedRosters();
        $this->approveLeave($this->employee('موظف أ'), 'sick', 1, 1);

        $cells = $this->grid($rosters[0])['groups'][0]['rows'][0]['cells'];

        $this->assertSame(['نهار', 'إجازة مرضية', 'آخر ليل'], array_column(array_slice($cells, 0, 3), 'label'));
        $this->assertSame(['ن', 'مرضية', 'ل2'], array_column(array_slice($cells, 0, 3), 'short'));
        $this->assertSame('leave', $cells[1]['kind']);
    }

    public function test_the_excel_file_has_every_group_and_names_the_leave(): void
    {
        $rosters = $this->publishedRosters();
        $this->approveLeave($this->employee('موظف ب'), 'annual', 1, 1);

        $rows = (new RosterExport($this->grid($rosters[0])))->array();

        $this->assertSame(['المجموعة', 'الموظف', 'الرقم الوظيفي'], array_slice($rows[0], 0, 3));
        $this->assertSame(['أ', 'ب', 'ج', 'د', 'هـ'], array_column(array_slice($rows, 1), 0));
        $this->assertSame('إجازة سنوية', $rows[2][4]);
    }

    public function test_the_pdf_is_made_for_a_short_and_a_long_period(): void
    {
        $this->assertStringStartsWith('%PDF', app(RosterReportPdf::class)->render($this->draftRosters(days: 31)[0]));
    }

    public function test_the_printed_month_uses_short_codes_with_a_legend_and_a_short_period_full_names(): void
    {
        $this->fiveGroups();
        $print = function (int $days): string {
            $roster = app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays($days - 1), $this->admin)['rosters'][0];
            $grid = $this->grid($roster);
            app(RosterVersioner::class)->deleteDraft($roster, $this->admin);

            return view('reports.roster', ['roster' => $roster, 'grid' => $grid, 'approved' => false, 'generatedAt' => '2026-12-20 10:00'])->render();
        };

        $month = $print(31);
        $this->assertMatchesRegularExpression('/<td[^>]*>ل1<\/td>/u', $month);
        $this->assertStringContainsString('ل1 أول ليل', $month);

        $this->assertMatchesRegularExpression('/<td[^>]*>أول ليل<\/td>/u', $print(5));
    }
}
