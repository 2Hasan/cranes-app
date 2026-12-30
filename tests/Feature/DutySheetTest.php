<?php

namespace Tests\Feature;

use App\Filament\Exports\EmployeeExporter;
use App\Filament\Pages\DailySheetPage;
use App\Filament\Resources\CallSigns\Pages\ManageCallSigns;
use App\Filament\Resources\DayStaff\Pages\ManageDayStaff;
use App\Filament\Resources\Employees\Pages\ManageEmployees;
use App\Models\CallSign;
use App\Models\DayNote;
use App\Models\Employee;
use App\Models\Roster;
use App\Services\DutySheet;
use App\Services\DutySheetPdf;
use App\Services\EmployeeImporter;
use App\Services\RosterEditor;
use App\Services\RosterGenerator;
use App\Services\RosterVersioner;
use Filament\Actions\Exports\ExportColumn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/**
 * The duties sheet: who works each shift of a day with their number, rank, phone and system username, and the vehicle and
 * street of their call sign. On the first day «أ» is on day, «هـ» on first night and «د» on last night.
 */
class DutySheetTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    /** @var array<string, Roster> By the letter of the group. */
    private array $rosters;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-04 08:00');
        $this->setUpRosters();
        $this->rosters = array_combine(['أ', 'ب', 'ج', 'د', 'هـ'], $this->publishedRosters());

        $this->employee('موظف أ')->update(['employee_number' => '90001', 'job_title' => 'رقيب', 'phone' => '37000001', 'system_username' => 'AMTest']);
        $sign = CallSign::query()->create(['code' => 'س1', 'sort_order' => 1, 'is_active' => true, 'vehicle' => 'سطحة ( 1 )', 'street' => 'شارع الشيخ خليفة بن سلمان']);
        $this->entry($this->rosters['أ'], 'موظف أ')->update(['call_sign_id' => $sign->getKey()]);
    }

    /** @return array<string, mixed> */
    private function sheet(int $offset = 0): array
    {
        return app(DutySheet::class)->between($this->start()->addDays($offset), $this->start()->addDays($offset))[0];
    }

    /** @return array<string, list<string>> The names under each shift. */
    private function names(array $sheet): array
    {
        return collect($sheet['shifts'])->mapWithKeys(fn (array $shift): array => [$shift['name'] => array_column($shift['people'], 'name')])->all();
    }

    private function page(): Testable
    {
        return Livewire::actingAs($this->admin)->test(DailySheetPage::class)->set('dayDate', $this->date());
    }

    public function test_each_shift_lists_who_works_it_with_their_details_and_place(): void
    {
        $sheet = $this->sheet();

        $this->assertSame(['نهار' => ['موظف أ'], 'أول ليل' => ['موظف هـ'], 'آخر ليل' => ['موظف د']], $this->names($sheet));
        $this->assertSame([
            'number' => '90001',
            'rank' => 'رقيب',
            'name' => 'موظف أ',
            'phone' => '37000001',
            'username' => 'AMTest',
            'vehicle' => 'سطحة ( 1 )',
            'street' => 'شارع الشيخ خليفة بن سلمان',
            'note' => null,
        ], $sheet['shifts'][0]['people'][0]);
    }

    public function test_someone_without_a_sign_or_details_has_empty_places(): void
    {
        $person = $this->sheet()['shifts'][1]['people'][0];

        $this->assertSame(['', '', ''], [$person['username'], $person['vehicle'], $person['street']]);
    }

    public function test_those_away_are_left_out_and_their_shift_stays(): void
    {
        $this->approveLeave($this->employee('موظف هـ'), 'annual', 0, 0);

        $this->assertSame(['نهار' => ['موظف أ'], 'أول ليل' => [], 'آخر ليل' => ['موظف د']], $this->names($this->sheet()));
    }

    public function test_changes_waiting_for_approval_are_not_on_it(): void
    {
        app(RosterVersioner::class)->newDraft($this->rosters['ج'], $this->admin, 'تعديل');
        app(RosterEditor::class)->setShift($this->entry($this->rosters['ج'], 'موظف ج'), $this->shift('day'), 'سبب');

        $this->assertSame(['موظف أ'], $this->names($this->sheet())['نهار']);
    }

    public function test_the_task_of_the_day_is_written_with_the_place(): void
    {
        DayNote::query()->create(['employee_id' => $this->employee('موظف أ')->getKey(), 'work_date' => $this->date(), 'body' => 'مرافقة موكب', 'created_by' => $this->admin->getKey()]);

        $html = view('reports.duty-sheet', ['sheet' => $this->sheet()])->render();

        $this->assertStringContainsString('جدول الرافعات يوم الثلاثاء الموافق 2027-01-05', strip_tags($html));
        $this->assertMatchesRegularExpression('~شارع الشيخ خليفة بن سلمان\s*<br>.*مرافقة موكب~su', $html);
        $this->assertStringContainsString('TSD/F12/V02', $html);
    }

    public function test_the_page_switches_to_the_duties_and_both_downloads_follow_it(): void
    {
        $page = $this->page()
            ->assertSee('الواجبات')
            ->assertDontSee('37000001')
            ->set('show', 'duties')
            ->assertSee('37000001')
            ->assertSee('سطحة ( 1 )')
            ->assertDontSee('إظهار من ليست لديه نوبة');

        $page->callAction('pdf')->assertFileDownloaded('واجب الرافعات يوم الثلاثاء 2027-01-05.pdf');
        $this->assertStringContainsString('واجب الرافعات يوم الثلاثاء 2027-01-05', $page->instance()->shareName());

        $page->set('show', 'schedule')->callAction('pdf')->assertFileDownloaded('daily-sheet-2027-01-05.pdf');
    }

    public function test_the_duties_of_several_days_have_a_page_each(): void
    {
        $pdf = app(DutySheetPdf::class)->render($this->start(), $this->start()->addDays(2));

        $this->assertSame(3, preg_match_all('~/Type /Page\b(?!s)~', $pdf));
        $this->assertMatchesRegularExpression('~/MediaBox \[0 0 841\.\d+ 595\.\d+\]~', $pdf);

        $this->page()->set('mode', 'range')->set('lastDate', $this->date(2))->set('show', 'duties')
            ->callAction('pdf')->assertFileDownloaded('واجب الرافعات 2027-01-05_2027-01-07.pdf');
    }

    public function test_a_crowded_day_is_made_smaller_to_stay_on_its_page(): void
    {
        foreach (range(1, 24) as $number) {
            $this->member($this->rosters['أ']->group, "زميل {$number}");
        }

        app(RosterGenerator::class)->addMissing($this->rosters['أ']->latestVersion());

        $this->assertSame(1, preg_match_all('~/Type /Page\b(?!s)~', app(DutySheetPdf::class)->render($this->start(), $this->start())));
    }

    public function test_only_those_who_see_employees_see_their_duties(): void
    {
        $planner = $this->userWithRole('employee');
        $planner->givePermissionTo('rosters.manage');

        Livewire::actingAs($planner)
            ->withQueryParams(['show' => 'duties', 'day' => $this->date()])
            ->test(DailySheetPage::class)
            ->assertDontSee('الواجبات')
            ->assertDontSee('37000001')
            ->assertSee('موظف أ');
    }

    public function test_editing_goes_back_to_the_schedule(): void
    {
        $this->page()->set('show', 'duties')->callAction('edit')->assertSet('show', 'schedule')->assertDontSee('37000001');
    }

    public function test_the_vehicle_and_street_are_kept_with_the_call_sign(): void
    {
        $sign = CallSign::query()->where('code', 'س1')->firstOrFail();

        Livewire::actingAs($this->admin)
            ->test(ManageCallSigns::class)
            ->callTableAction('edit', $sign, data: ['vehicle' => 'سطحة ( 9 )', 'street' => 'شارع الملك فيصل'])
            ->assertHasNoTableActionErrors();

        $this->assertSame(['سطحة ( 9 )', 'شارع الملك فيصل'], [$sign->fresh()->vehicle, $sign->fresh()->street]);
        $this->assertSame('شارع الملك فيصل', $this->sheet()['shifts'][0]['people'][0]['street']);
    }

    public function test_the_update_fills_the_vehicles_and_the_streets_of_the_signs_in_use(): void
    {
        $update = require database_path('migrations/2026_12_30_100100_add_duty_details.php');
        $update->down();

        foreach (['ش3', 'ش 4', 'س5', 'س6', 'قائد'] as $order => $code) {
            CallSign::query()->create(['code' => $code, 'sort_order' => $order + 2, 'is_active' => true]);
        }

        $update->up();

        $khalifa = 'شارع الشيخ خليفة بن سلمان ( مكان التوقف دوار 17 )';
        $isa = 'شارع الشيخ عيسى بن سلمان';
        $this->assertSame([
            'س1' => ['سطحة ( 1 )', $khalifa],
            'ش3' => ['شوكية ( 3 )', $khalifa],
            'ش 4' => ['شوكية ( 4 )', $isa],
            'س5' => ['سطحة ( 5 )', $isa],
            'س6' => ['سطحة ( 6 )', null],
            'قائد' => [null, null],
        ], CallSign::query()->orderBy('sort_order')->get()->mapWithKeys(fn (CallSign $sign): array => [$sign->code => [$sign->vehicle, $sign->street]])->all());
    }

    public function test_the_username_is_saved_from_both_staff_windows(): void
    {
        $day = Employee::factory()->day()->create();
        $hours = ['starts_at' => '07:00', 'ends_at' => '14:00', 'working_weekdays' => [0, 1]];

        Livewire::actingAs($this->admin)->test(ManageEmployees::class)
            ->callTableAction('edit', $this->employee('موظف هـ'), data: ['system_username' => 'testuser'])
            ->assertHasNoTableActionErrors();
        Livewire::actingAs($this->admin)->test(ManageDayStaff::class)
            ->callTableAction('edit', $day, data: ['system_username' => 'office1', ...$hours])
            ->assertHasNoTableActionErrors();

        $this->assertSame('testuser', $this->employee('موظف هـ')->system_username);
        $this->assertSame('office1', $day->fresh()->system_username);
    }

    public function test_the_phone_and_username_come_from_a_file_and_go_to_one(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'employees').'.csv';
        file_put_contents($path, "الرقم الوظيفي,الاسم الكامل,رقم الهاتف,اسم المستخدم\n90001,موظف أ,37000002,NewName\n");
        $importer = app(EmployeeImporter::class);
        $importer->import($importer->preview($path)['rows']);

        $this->assertSame(['37000002', 'NewName'], [$this->employee('موظف أ')->phone, $this->employee('موظف أ')->system_username]);
        $this->assertSame(
            ['phone' => 'رقم الهاتف', 'system_username' => 'اسم المستخدم'],
            collect(EmployeeExporter::getColumns())
                ->mapWithKeys(fn (ExportColumn $column): array => [$column->getName() => $column->getLabel()])
                ->only(['phone', 'system_username'])
                ->all(),
        );
    }
}
