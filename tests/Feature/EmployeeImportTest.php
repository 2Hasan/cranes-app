<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Filament\Resources\Employees\Pages\ManageEmployees;
use App\Models\Employee;
use App\Models\WorkGroup;
use App\Services\EmployeeImporter;
use App\Services\EmployeeService;
use App\Services\GroupMembership;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\BuildsRosters;
use Tests\TestCase;

/** Importing a sheet that names people who are already there: what passes the preview is then saved. */
class EmployeeImportTest extends TestCase
{
    use BuildsRosters;
    use RefreshDatabase;

    private WorkGroup $first;

    private WorkGroup $second;

    /** Two groups, ten days after they started. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRosters();
        $this->travelTo($this->start()->setTime(9, 0));
        $this->first = WorkGroup::factory()->create(['name' => 'المجموعة أ']);
        $this->second = WorkGroup::factory()->create(['name' => 'المجموعة ب']);
        $this->travelTo($this->start()->addDays(10)->setTime(9, 0));
    }

    private function employeeNumbered(string $number): Employee
    {
        return Employee::factory()->create([
            'employee_number' => $number,
            'full_name' => 'خالد',
            'status' => EmployeeStatus::Active,
            'start_date' => null,
        ]);
    }

    /** @return array<string, mixed> The preview of a sheet with one row. */
    private function preview(string $headers, string $row): array
    {
        $path = tempnam(sys_get_temp_dir(), 'employees').'.csv';
        file_put_contents($path, "الرقم الوظيفي,الاسم الكامل,{$headers}\n{$row}\n");

        return app(EmployeeImporter::class)->preview($path);
    }

    /** @return array{created: int, updated: int} */
    private function import(string $headers, string $row): array
    {
        $preview = $this->preview($headers, $row);
        $this->assertSame([], $preview['errors']);

        return app(EmployeeImporter::class)->import($preview['rows']);
    }

    /** @return list<array{string, string, ?string}> Each placement as its group, first day and last day. */
    private function placements(Employee $employee): array
    {
        return $employee->groupAssignments()->with('group')->orderBy('starts_on')->get()
            ->map(fn ($placement): array => [$placement->group->name, $placement->starts_on->toDateString(), $placement->ends_on?->toDateString()])
            ->all();
    }

    public function test_someone_listed_with_their_own_group_is_updated_and_stays_in_it(): void
    {
        $employee = $this->employeeNumbered('2001');
        app(GroupMembership::class)->assign($employee, $this->first, $this->start());

        $this->assertSame(['created' => 0, 'updated' => 1], $this->import('المجموعة', '2001,خالد سعد,المجموعة أ'));
        $this->assertSame('خالد سعد', $employee->refresh()->full_name);

        $this->import('المجموعة,تاريخ المباشرة', '2001,خالد سعد,المجموعة أ,2025-03-01');
        $this->assertSame('2025-03-01', $employee->refresh()->start_date->toDateString());
        $this->assertSame([['المجموعة أ', $this->date(), null]], $this->placements($employee));
    }

    public function test_someone_about_to_join_a_group_keeps_that_date_and_cannot_be_put_in_another(): void
    {
        $employee = $this->employeeNumbered('2001');
        app(GroupMembership::class)->assign($employee, $this->first, $this->start()->addDays(15));

        $this->import('المجموعة', '2001,خالد,المجموعة أ');
        $this->assertSame([['المجموعة أ', $this->date(15), null]], $this->placements($employee));

        $errors = $this->preview('المجموعة', '2001,خالد,المجموعة ب')['errors'];
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('الموظف في مجموعة أخرى', $errors[0]);
    }

    public function test_someone_who_left_their_group_is_placed_from_today_whatever_day_they_were_hired(): void
    {
        $employee = $this->employeeNumbered('2001');
        app(GroupMembership::class)->assign($employee, $this->first, $this->start());
        app(GroupMembership::class)->release($employee, $this->first, $this->start()->addDays(5));

        $this->import('المجموعة,تاريخ المباشرة', '2001,خالد,المجموعة ب,2025-03-01');

        $this->assertSame(
            [['المجموعة أ', $this->date(), $this->date(4)], ['المجموعة ب', $this->date(10), null]],
            $this->placements($employee),
        );
    }

    public function test_someone_never_in_a_group_is_placed_from_the_day_they_were_hired(): void
    {
        $employee = $this->employeeNumbered('2001');

        $this->import('المجموعة,تاريخ المباشرة', '2001,خالد,المجموعة أ,'.$this->date(3));

        $this->assertSame([['المجموعة أ', $this->date(3), null]], $this->placements($employee));
    }

    public function test_a_deleted_employee_comes_back_with_the_day_they_were_hired_in_the_sheet(): void
    {
        $employee = $this->employeeNumbered('2001');
        app(GroupMembership::class)->assign($employee, $this->first, $this->start());
        app(EmployeeService::class)->delete($employee, 'خطأ في الإدخال');

        $this->import('المجموعة,تاريخ المباشرة', '2001,خالد,المجموعة أ,2025-03-01');

        $this->assertFalse($employee->refresh()->trashed());
        $this->assertSame([['المجموعة أ', $this->date(), null]], $this->placements($employee));
    }

    public function test_the_words_of_the_exported_sheet_are_understood(): void
    {
        $employee = $this->employeeNumbered('2001');
        $employee->update(['status' => EmployeeStatus::Suspended]);

        foreach (EmployeeStatus::cases() as $status) {
            $this->import('الحالة,تاريخ المباشرة', "2001,خالد,{$status->getLabel()},2025-03-01 00:00:00");
            $this->assertSame($status, $employee->refresh()->status);
        }

        $this->assertSame('2025-03-01', $employee->start_date->toDateString());
    }

    public function test_a_refusal_when_confirming_names_the_person_and_saves_nobody(): void
    {
        $employee = $this->employeeNumbered('2001');
        $rows = $this->preview('المجموعة', "2000,سالم,المجموعة أ\n2001,خالد سعد,المجموعة أ")['rows'];

        // Placed by someone else between the preview and the confirmation.
        app(GroupMembership::class)->assign($employee, $this->second, $this->start()->addDays(10));
        $this->actingAs($this->admin);
        cache()->put('employee-import:'.$this->admin->getKey(), $rows);

        Livewire::test(ManageEmployees::class)
            ->callAction('confirmImport')
            ->assertNotified(Notification::make()
                ->title('لم يُستورد أي موظف')
                ->body('خالد سعد (2001): الموظف في مجموعة بالفعل. النقل بين المجموعات يتم من شاشة النقل الذكي.')
                ->danger()
                ->persistent());

        $this->assertSame('خالد', $employee->refresh()->full_name);
        $this->assertDatabaseMissing('employees', ['employee_number' => '2000']);

        $this->expectException(ValidationException::class);
        app(EmployeeImporter::class)->import($rows);
    }
}
