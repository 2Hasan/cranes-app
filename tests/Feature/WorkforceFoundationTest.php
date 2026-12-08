<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\EmployeeImporter;
use App\Services\EmployeeService;
use App\Services\GroupMembership;
use App\Services\WorkforceSettings;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class WorkforceFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_group_membership_is_effective_dated(): void
    {
        $employee = Employee::factory()->create();
        $alpha = WorkGroup::factory()->create(['name' => 'المجموعة أ']);

        app(GroupMembership::class)->assign($employee, $alpha, CarbonImmutable::parse('2026-01-01'));

        $this->assertSame($alpha->getKey(), $employee->groupOn(CarbonImmutable::parse('2026-06-01'))->getKey());
        $this->assertNull($employee->groupOn(CarbonImmutable::parse('2025-12-31')));
    }

    public function test_an_assigned_employee_cannot_be_placed_in_another_group_without_a_transfer(): void
    {
        $employee = Employee::factory()->create();
        $alpha = WorkGroup::factory()->create(['name' => 'المجموعة أ']);
        $beta = WorkGroup::factory()->create(['name' => 'المجموعة ب']);
        $membership = app(GroupMembership::class);

        $membership->assign($employee, $alpha, CarbonImmutable::parse('2026-01-01'));

        $this->expectException(ValidationException::class);

        $membership->assign($employee, $beta, CarbonImmutable::parse('2026-03-01'));
    }

    public function test_a_placement_before_a_later_assignment_is_refused(): void
    {
        $employee = Employee::factory()->create();
        $alpha = WorkGroup::factory()->create(['name' => 'المجموعة أ']);
        $membership = app(GroupMembership::class);

        $membership->assign($employee, $alpha, CarbonImmutable::parse('2026-03-01'));

        $this->expectException(ValidationException::class);

        $membership->assign($employee, $alpha, CarbonImmutable::parse('2026-01-01'));
    }

    public function test_an_employee_update_audits_only_the_changed_fields(): void
    {
        $service = app(EmployeeService::class);
        $employee = $service->save([
            'employee_number' => '1001',
            'full_name' => 'أحمد',
            'work_type' => WorkType::Shift,
            'status' => EmployeeStatus::Active,
        ]);

        $service->save(['full_name' => 'أحمد علي'], $employee, reason: 'تصحيح الاسم');

        $log = AuditLog::query()->where('action', 'employee.update')->firstOrFail();

        $this->assertSame(['full_name' => 'أحمد'], $log->before);
        $this->assertSame(['full_name' => 'أحمد علي'], $log->after);
        $this->assertSame('تصحيح الاسم', $log->reason);
    }

    public function test_audit_entries_cannot_be_changed_or_removed(): void
    {
        $log = AuditLog::create(['action' => 'test.entry', 'created_at' => now()]);

        try {
            $log->update(['action' => 'changed']);
            $this->fail('An audit entry was updated.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);

        $log->delete();
    }

    public function test_settings_have_defaults_and_each_save_is_audited(): void
    {
        $settings = app(WorkforceSettings::class);

        $this->assertSame(10, $settings->get('rest_min_hours'));

        $settings->save(['rest_min_hours' => 12], 'تعديل الراحة');

        $this->assertSame(12, $settings->get('rest_min_hours'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.update', 'reason' => 'تعديل الراحة']);
    }

    public function test_workforce_permissions_follow_the_roles(): void
    {
        $employee = User::factory()->create();
        $employee->assignRole('employee');

        $supervisor = User::factory()->create();
        $supervisor->assignRole('supervisor');

        $this->assertTrue($employee->can('leave.request'));
        $this->assertFalse($employee->can('employees.view'));
        $this->assertFalse($employee->can('settings.manage'));

        $this->assertTrue($supervisor->can('employees.view'));
        $this->assertFalse($supervisor->can('settings.manage'));
    }

    public function test_the_employees_page_opens_for_a_supervisor_and_not_for_an_employee(): void
    {
        $supervisor = User::factory()->create(['is_active' => true]);
        $supervisor->assignRole('supervisor');

        $employee = User::factory()->create(['is_active' => true]);
        $employee->assignRole('employee');

        $this->actingAs($supervisor)->get('/admin/employees')->assertOk();
        $this->actingAs($employee)->get('/admin/employees')->assertForbidden();
    }

    public function test_the_workforce_admin_pages_open_for_an_admin(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        foreach (['/admin/work-groups', '/admin/departments', '/admin/audit-logs', '/admin/workforce-settings-page'] as $path) {
            $this->actingAs($admin)->get($path)->assertOk();
        }
    }

    public function test_a_spreadsheet_with_errors_imports_nothing(): void
    {
        $path = $this->writeCsv("الرقم الوظيفي,الاسم الكامل\n1001,أحمد\n1001,سالم\n");

        $preview = app(EmployeeImporter::class)->preview($path);

        $this->assertSame([], $preview['rows']);
        $this->assertNotEmpty($preview['errors']);
        $this->assertStringContainsString('مكرر', $preview['errors'][0]);
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_a_valid_spreadsheet_imports_employees_and_places_them_in_their_group(): void
    {
        WorkGroup::factory()->create(['name' => 'المجموعة أ']);

        $path = $this->writeCsv("الرقم الوظيفي,الاسم الكامل,المجموعة,نوع الدوام\n2001,خالد,المجموعة أ,نوبات\n");

        $preview = app(EmployeeImporter::class)->preview($path);

        $this->assertSame([], $preview['errors']);
        $this->assertSame(1, $preview['created']);

        $result = app(EmployeeImporter::class)->import($preview['rows']);

        $this->assertSame(['created' => 1, 'updated' => 0], $result);

        $employee = Employee::query()->where('employee_number', '2001')->firstOrFail();

        $this->assertSame(WorkType::Shift, $employee->work_type);
        $this->assertSame('المجموعة أ', $employee->groupOn(now())?->name);
    }

    private function writeCsv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'employees').'.csv';

        file_put_contents($path, $content);

        return $path;
    }
}
