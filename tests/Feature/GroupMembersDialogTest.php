<?php

namespace Tests\Feature;

use App\Filament\Resources\WorkGroups\Pages\ManageWorkGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

class GroupMembersDialogTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
    }

    public function test_someone_who_joins_later_is_listed_with_the_day_they_join(): void
    {
        $group = $this->group('أ');
        $this->member($group, 'موظف لاحق', $this->start()->addDays(10));
        $this->travelTo($this->start()->addDays(3));

        Livewire::actingAs($this->admin)
            ->test(ManageWorkGroups::class)
            ->mountTableAction('members', $group)
            ->assertMountedActionModalSee(['الأعضاء الحاليون', 'موظف أ', 'ينضمون لاحقاً', 'موظف لاحق (من 15/1/2027)']);
    }

    public function test_nothing_is_said_about_joining_later_when_nobody_does(): void
    {
        $group = $this->group('أ');
        $this->travelTo($this->start()->addDays(3));

        Livewire::actingAs($this->admin)
            ->test(ManageWorkGroups::class)
            ->mountTableAction('members', $group)
            ->assertMountedActionModalSee('موظف أ')
            ->assertMountedActionModalDontSee('ينضمون لاحقاً');
    }
}
