<?php

namespace Tests\Feature;

use App\Filament\Pages\WorkforceSettingsPage;
use App\Services\WorkforceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

class WorkforceSettingsPageTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    public function test_a_setting_that_makes_no_sense_is_not_saved(): void
    {
        Livewire::actingAs($this->admin)->test(WorkforceSettingsPage::class)
            ->set('data.rest_min_hours', 'عشر')
            ->set('data.leave_year_start', '1 يناير')
            ->callAction('save')
            ->assertHasErrors(['data.rest_min_hours', 'data.leave_year_start']);

        $this->assertSame(10, (int) app(WorkforceSettings::class)->get('rest_min_hours'));
    }

    public function test_the_leave_balance_has_no_cap_until_one_is_set(): void
    {
        $page = Livewire::actingAs($this->admin)->test(WorkforceSettingsPage::class)
            ->assertSet('data.leave_carry_over_max_days', 0)
            ->assertSee('0 يعني أن الرصيد يُرحَّل كاملاً ولا يُحذف منه شيء.');

        $page->set('data.leave_carry_over_max_days', -1)->callAction('save')->assertHasErrors(['data.leave_carry_over_max_days']);
        $page->set('data.leave_carry_over_max_days', 15)->callAction('save')->assertHasNoErrors();

        $this->assertSame(15, (int) app(WorkforceSettings::class)->get('leave_carry_over_max_days'));
    }

    public function test_the_settings_are_saved(): void
    {
        Livewire::actingAs($this->admin)->test(WorkforceSettingsPage::class)
            ->set('data.rest_min_hours', 12)
            ->callAction('save')
            ->assertHasNoErrors()
            ->assertNotified('تم حفظ الإعدادات');

        $this->assertSame(12, (int) app(WorkforceSettings::class)->get('rest_min_hours'));
    }
}
