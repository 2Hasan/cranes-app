<?php

namespace Tests\Feature;

use App\Filament\Resources\Rosters\Pages\ViewRoster;
use App\Models\AuditLog;
use App\Models\CallSign;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Services\CallSigns;
use App\Services\RosterApprover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/** Changing a call sign without a reason, and swapping the signs of two people by tapping them. */
class SignSwapTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    /** Group «أ», with three people on the day shift under these signs on the first day. */
    private Roster $roster;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();

        foreach (['س1', 'ش3', 'س5'] as $order => $code) {
            CallSign::query()->create(['code' => $code, 'sort_order' => $order, 'is_active' => true]);
        }

        $group = $this->group('أ');
        $this->member($group, 'سالم');
        $this->member($group, 'مجاهد');
        $this->roster = $this->generate($group);
        $this->sign('موظف أ', 'س1');
        $this->sign('سالم', 'ش3');
        $this->sign('مجاهد', 'س5');
    }

    private function sign(string $name, string $code): void
    {
        $this->entry($this->roster, $name)->update(['call_sign_id' => CallSign::query()->where('code', $code)->value('id')]);
    }

    private function signOf(string $name, int $offset = 0): ?string
    {
        return $this->entry($this->roster, $name, $offset)->callSign?->code;
    }

    private function page(): Testable
    {
        return Livewire::actingAs($this->admin)->test(ViewRoster::class, ['record' => $this->roster->getKey()])->set('dayDate', $this->date());
    }

    /** The page with someone picked and «تبديل النداء» pressed. */
    private function swapping(string $name): Testable
    {
        return $this->page()
            ->call('clickCell', $this->entry($this->roster, $name)->getKey())
            ->assertSee('تبديل النداء')
            ->call('startSignSwap');
    }

    public function test_a_call_sign_is_changed_without_a_reason(): void
    {
        $free = CallSign::query()->create(['code' => 'س7', 'sort_order' => 7, 'is_active' => true]);

        $this->page()
            ->callAction('changeSign', ['call_sign_id' => $free->getKey(), 'reason' => null], ['entry' => $this->entry($this->roster, 'سالم')->getKey()])
            ->assertHasNoActionErrors()
            ->assertNotified('تم تغيير النداء');

        $this->assertSame('س7', $this->signOf('سالم'));
    }

    public function test_changing_to_a_taken_sign_names_who_has_it_and_the_way_to_swap(): void
    {
        $this->actingAs($this->admin);

        try {
            app(CallSigns::class)->setManual($this->entry($this->roster, 'سالم'), CallSign::query()->where('code', 'س1')->firstOrFail(), $this->admin);
            $this->fail('A sign someone has on the shift was given to another.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('موظف أ', $exception->getMessage());
            $this->assertStringContainsString('«تبديل النداء»', $exception->getMessage());
        }
    }

    public function test_two_taps_swap_the_signs_and_leave_the_shifts_alone(): void
    {
        $page = $this->swapping('سالم')
            ->assertSee('ليأخذ كل منهما نداء الآخر')
            ->assertDontSee('نقل إلى هنا')
            ->call('clickCell', $this->entry($this->roster, 'موظف أ')->getKey())
            ->assertSee('تم تبديل النداء')
            ->assertSet('swapFirst', null)
            ->assertSet('swapsSign', false);

        $this->assertSame(['ش3', 'س1', 'س5'], [$this->signOf('موظف أ'), $this->signOf('سالم'), $this->signOf('مجاهد')]);
        $this->assertSame($this->shift('day')->getKey(), $this->entry($this->roster, 'سالم')->shift_type_id);
        $this->assertSame(2, AuditLog::query()->where('action', 'call_sign.swap')->count());

        $page->call('undoLastSwap');

        $this->assertSame(['س1', 'ش3'], [$this->signOf('موظف أ'), $this->signOf('سالم')]);
    }

    public function test_the_next_pick_after_a_sign_swap_swaps_shifts_again(): void
    {
        $page = $this->swapping('سالم')->call('clearSwapFirst')->assertSet('swapsSign', false);

        $page->call('clickCell', $this->entry($this->roster, 'سالم')->getKey())
            ->call('clickCell', $this->entry($this->roster, 'موظف أ')->getKey())
            ->assertNotified('الاثنان على النوبة نفسها');

        $this->assertSame('ش3', $this->signOf('سالم'));
    }

    public function test_someone_without_a_sign_takes_the_other_ones(): void
    {
        $this->entry($this->roster, 'مجاهد')->update(['call_sign_id' => null]);

        $this->swapping('سالم')->call('clickCell', $this->entry($this->roster, 'مجاهد')->getKey());

        $this->assertSame([null, 'ش3'], [$this->signOf('سالم'), $this->signOf('مجاهد')]);
    }

    public function test_someone_who_is_off_has_no_sign_to_swap(): void
    {
        $resting = $this->group('د', -3);
        $other = $this->generate($resting);

        $this->swapping('سالم')
            ->call('clickCell', $this->entry($other, 'موظف د')->getKey())
            ->assertNotified('لم يتم تبديل النداء');

        $this->assertSame('ش3', $this->signOf('سالم'));
    }

    public function test_a_swap_that_repeats_a_sign_on_another_shift_is_refused(): void
    {
        $night = $this->group('هـ', -1);
        $this->member($night, 'ليلي');
        $other = $this->generate($night);
        $sign = fn (string $code): int => CallSign::query()->where('code', $code)->value('id');
        $this->entry($other, 'موظف هـ')->update(['call_sign_id' => $sign('ش3')]);
        $this->entry($other, 'ليلي')->update(['call_sign_id' => $sign('س1')]);

        $this->swapping('موظف أ')
            ->call('clickCell', $this->entry($other, 'موظف هـ')->getKey())
            ->assertNotified('لم يتم تبديل النداء');

        $this->assertSame('س1', $this->signOf('موظف أ'));
        $this->assertSame('ش3', $this->entry($other, 'موظف هـ')->callSign->code);
    }

    public function test_on_an_approved_roster_the_swap_waits_for_approval(): void
    {
        $this->publish();

        $this->page()
            ->callAction('edit')
            ->call('clickCell', $this->entry($this->roster, 'سالم')->getKey())
            ->call('startSignSwap')
            ->call('clickCell', $this->entry($this->roster, 'مجاهد')->getKey());

        $published = $this->roster->publishedVersion()->entries()->whereDate('work_date', $this->date())->get();

        $this->assertFalse($this->roster->latestVersion()->isApproved());
        $this->assertSame('س5', $this->signOf('سالم'));
        $this->assertSame('ش3', $published->first(fn (RosterEntry $entry): bool => $entry->employee->full_name === 'سالم')->callSign->code);
    }

    public function test_the_button_is_only_for_those_who_manage_call_signs(): void
    {
        $planner = $this->userWithRole('employee');
        $planner->givePermissionTo('rosters.manage');

        Livewire::actingAs($planner)
            ->test(ViewRoster::class, ['record' => $this->roster->getKey()])
            ->set('dayDate', $this->date())
            ->call('clickCell', $this->entry($this->roster, 'سالم')->getKey())
            ->assertDontSee('تبديل النداء')
            ->call('startSignSwap')
            ->assertSet('swapsSign', false);
    }

    private function publish(): void
    {
        app(RosterApprover::class)->approve($this->roster->latestVersion(), $this->admin, 'اعتماد');
    }
}
