<?php

namespace Tests\Feature;

use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Models\Roster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * The roster page showing every day of the period one under the other, or the days between two dates.
 */
class RosterRangeViewTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    private Roster $roster;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-04 08:00');
        $this->setUpRosters();
        $this->roster = $this->publishedRosters(10)[0];
    }

    private function page(): Testable
    {
        return Livewire::actingAs($this->admin)->test(ViewRoster::class, ['record' => $this->roster->getKey()]);
    }

    /** @return list<string> */
    private function shown(Testable $page): array
    {
        return array_column($page->instance()->sheets(), 'date');
    }

    public function test_every_day_of_the_roster_is_shown_together(): void
    {
        $page = $this->page()->set('gridMode', 'all');

        $this->assertSame(array_map($this->date(...), range(0, 9)), $this->shown($page));
        $page->assertSet('fromDate', $this->date())->assertSet('toDate', $this->date(9))->assertSee('14/1/2027');
    }

    public function test_only_the_days_between_two_dates_are_shown(): void
    {
        $page = $this->page()->set('gridMode', 'all')->set('fromDate', $this->date(2))->set('toDate', $this->date(4));

        $this->assertSame([$this->date(2), $this->date(3), $this->date(4)], $this->shown($page));

        $this->assertCount(10, $this->shown($page->call('showWholePeriod')));
    }

    public function test_the_other_end_follows_when_the_dates_cross(): void
    {
        $page = $this->page()->set('gridMode', 'all')->set('toDate', $this->date(3))->set('fromDate', $this->date(6));
        $this->assertSame([$this->date(6)], $this->shown($page));

        $page->set('toDate', $this->date(1));
        $this->assertSame([$this->date(1)], $this->shown($page));
    }

    public function test_a_date_outside_the_roster_or_an_empty_one_goes_back_to_its_end(): void
    {
        $page = $this->page()->set('gridMode', 'all')->set('fromDate', '2026-12-01')->set('toDate', '');

        $page->assertSet('fromDate', $this->date())->assertSet('toDate', $this->date(9));
    }

    public function test_the_dates_in_the_address_are_kept(): void
    {
        $page = Livewire::withQueryParams(['view' => 'all', 'from' => $this->date(1), 'to' => $this->date(2)])
            ->actingAs($this->admin)
            ->test(ViewRoster::class, ['record' => $this->roster->getKey()]);

        $this->assertSame([$this->date(1), $this->date(2)], $this->shown($page));
    }

    public function test_people_are_swapped_between_two_days_shown_together(): void
    {
        $page = $this->page()->set('gridMode', 'all')->callAction('edit');
        $first = $this->entry($this->roster, 'موظف أ', 0);

        $page->call('clickCell', $first->getKey())->assertSet('swapFirst', $first->getKey());

        $this->assertCount(10, $this->shown($page));
    }
}
