<?php

namespace Tests\Feature;

use App\Filament\Pages\SmartTransferPage;
use App\Models\GroupTransfer;
use App\Models\WorkGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

class SmartTransferPageTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    private function page(): Testable
    {
        return Livewire::actingAs($this->admin)->test(SmartTransferPage::class);
    }

    private function choose(string $employee, string $group, int $day): Testable
    {
        return $this->page()
            ->set('data.employee_id', $this->employee($employee)->getKey())
            ->set('data.work_group_id', WorkGroup::query()->where('name', $group)->value('id'))
            ->set('data.effective_on', $this->date($day));
    }

    public function test_the_move_is_shown_on_the_page_before_it_is_made(): void
    {
        $this->publishedRosters(10);
        $this->approveLeave($this->employee('موظف أ'), 'annual', 8, 9);

        $this->page()
            ->assertSet('data', fn (array $data): bool => array_key_exists('reason', $data) && array_key_exists('employee_id', $data))
            ->assertDontSee('أول نوبة في المجموعة الجديدة');

        $this->choose('موظف أ', 'المجموعة ب', 6)
            ->assertSeeHtmlInOrder(['من المجموعة أ إلى المجموعة ب', 'آخر نوبة عمل', 'أول نوبة في المجموعة الجديدة', 'إجازة سنوية من 13/1/2027 إلى 14/1/2027']);
        $this->assertDatabaseCount(GroupTransfer::class, 0);
    }

    public function test_confirming_asks_for_what_is_missing(): void
    {
        $this->fiveGroups();

        $this->page()->callAction('confirm')
            ->assertHasErrors(['data.employee_id', 'data.work_group_id', 'data.effective_on', 'data.reason']);

        $this->assertDatabaseCount(GroupTransfer::class, 0);
    }

    public function test_a_confirmed_move_puts_the_employee_in_the_new_group(): void
    {
        $this->publishedRosters(10);

        $this->choose('موظف أ', 'المجموعة ب', 6)
            ->set('data.reason', 'طلب الموظف')
            ->callAction('confirm')
            ->assertHasNoErrors()
            ->assertNotified('تم النقل وتسجيله')
            ->assertSet('data.employee_id', null)
            ->assertDontSee('أول نوبة في المجموعة الجديدة');

        $this->assertSame('المجموعة ب', $this->employee('موظف أ')->groupOn($this->start()->addDays(6))->name);
    }
}
