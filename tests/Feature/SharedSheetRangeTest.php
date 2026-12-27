<?php

namespace Tests\Feature;

use App\Filament\Pages\DailySheetPage;
use App\Services\DailySheet;
use App\Services\DailySheetPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/** The shared sheet of the days between two chosen dates. */
class SharedSheetRangeTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    /** The page on the days from one offset to another. */
    private function range(int $from, int $to): Testable
    {
        return Livewire::actingAs($this->admin)
            ->test(DailySheetPage::class)
            ->set('mode', 'range')
            ->set('dayDate', $this->date($from))
            ->set('lastDate', $this->date($to));
    }

    /** @return list<string> */
    private function datesOn(Testable $page): array
    {
        return array_column($page->instance()->sheets(), 'date');
    }

    public function test_the_page_shows_the_days_between_the_chosen_dates(): void
    {
        $this->publishedRosters(days: 9);

        $page = $this->range(1, 6);

        $this->assertSame(array_map($this->date(...), [1, 2, 3, 4, 5, 6]), $this->datesOn($page));
        $page->assertSee('موظف أ')
            ->assertSee('11/1/2027')
            ->assertDontSee('12/1/2027');
    }

    public function test_the_range_starts_on_the_days_that_were_on_show(): void
    {
        $page = Livewire::actingAs($this->admin)
            ->test(DailySheetPage::class)
            ->set('dayDate', $this->date())
            ->set('mode', 'week')
            ->set('mode', 'range');

        $page->assertSet('dayDate', $this->date())->assertSet('lastDate', $this->date(6));
    }

    public function test_a_last_day_before_the_first_one_moves_the_other_date(): void
    {
        $this->range(4, 2)->assertSet('dayDate', $this->date(2))->assertSet('lastDate', $this->date(2));

        $this->range(1, 3)->set('dayDate', $this->date(8))->assertSet('lastDate', $this->date(8));
    }

    public function test_an_emptied_last_day_leaves_the_first_day_alone(): void
    {
        $this->range(1, 3)->set('lastDate', '')
            ->assertSet('dayDate', $this->date(1))
            ->assertSet('lastDate', $this->date(1));
    }

    public function test_a_range_holds_a_month_at_most_and_keeps_the_date_just_chosen(): void
    {
        $page = $this->range(0, 30)->assertNotNotified();
        $this->assertCount(31, $page->instance()->sheets());

        $page->set('lastDate', $this->date(40))
            ->assertNotified('أقصى فترة 31 يوماً')
            ->assertSet('dayDate', $this->date(10))
            ->assertSet('lastDate', $this->date(40));

        $this->range(20, 40)->set('dayDate', $this->date(0))
            ->assertNotified('أقصى فترة 31 يوماً')
            ->assertSet('lastDate', $this->date(30));
    }

    public function test_a_link_opens_on_its_range_and_never_on_more_than_a_month(): void
    {
        $open = fn (string $to): Testable => Livewire::actingAs($this->admin)
            ->withQueryParams(['view' => 'range', 'day' => $this->date(), 'to' => $to])
            ->test(DailySheetPage::class);

        $this->assertCount(3, $open($this->date(2))->instance()->sheets());
        $this->assertCount(31, $open('2030-01-01')->instance()->sheets());
        $this->assertCount(1, $open('not a date')->instance()->sheets());
    }

    public function test_the_range_downloads_as_one_file_with_a_page_for_each_day(): void
    {
        $this->publishedRosters(days: 5);

        $this->range(1, 3)
            ->callAction('pdf')
            ->assertFileDownloaded('daily-sheet-'.$this->date(1).'_'.$this->date(3).'.pdf');

        $pdf = app(DailySheetPdf::class)->renderBetween($this->start()->addDay(), $this->start()->addDays(3));
        $this->assertSame(3, preg_match_all('~/Type /Page\b(?!s)~', $pdf));
    }

    public function test_the_sheets_of_a_range_follow_the_dates(): void
    {
        $this->publishedRosters(days: 3);

        $sheets = app(DailySheet::class)->between($this->start(), $this->start()->addDays(2));

        $this->assertSame(array_map($this->date(...), [0, 1, 2]), array_column($sheets, 'date'));
    }
}
