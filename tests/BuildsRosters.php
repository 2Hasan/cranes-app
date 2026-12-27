<?php

namespace Tests;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Pattern;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\GroupMembership;
use App\Services\LeaveRequests;
use App\Services\PatternAssignments;
use App\Services\RosterApprover;
use App\Services\RosterGenerator;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;

/**
 * Groups on the five-day cycle (day, first night, last night, rest, off) with a member each, and their rosters from
 * Tuesday 2027-01-05.
 */
trait BuildsRosters
{
    protected User $admin;

    /** Call from setUp(): seeds the roles and signs nobody in. */
    protected function setUpRosters(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->admin = $this->userWithRole('admin');
    }

    protected function userWithRole(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    protected function start(): CarbonImmutable
    {
        return CarbonImmutable::parse('2027-01-05');
    }

    protected function date(int $offset = 0): string
    {
        return $this->start()->addDays($offset)->toDateString();
    }

    protected function shift(string $code): ShiftType
    {
        return ShiftType::query()->where('code', $code)->firstOrFail();
    }

    protected function cycle(): Pattern
    {
        return Pattern::query()->where('name', 'دورة المجموعة')->first()
            ?? app(PatternAssignments::class)->savePattern(null, 'دورة المجموعة', [
                ['shift_type_id' => $this->shift('day')->getKey(), 'off_label' => null],
                ['shift_type_id' => $this->shift('first_night')->getKey(), 'off_label' => null],
                ['shift_type_id' => $this->shift('last_night')->getKey(), 'off_label' => null],
                ['shift_type_id' => null, 'off_label' => 'راحة'],
                ['shift_type_id' => null, 'off_label' => 'إجازة شفت'],
            ]);
    }

    /** Puts a group on the cycle, its first step $daysLater days after the start, in force from $startsOn. */
    protected function follow(WorkGroup $group, int $daysLater = 0, ?CarbonImmutable $startsOn = null): void
    {
        app(PatternAssignments::class)->assignGroup(
            $group,
            $this->cycle()->versions()->firstOrFail(),
            $this->start()->addDays($daysLater),
            $startsOn ?? $this->start(),
            $this->admin,
        );
    }

    /** A group on the cycle with one member, «موظف» and the group's letter. */
    protected function group(string $letter, int $daysLater = 0): WorkGroup
    {
        $group = WorkGroup::factory()->create(['name' => 'المجموعة '.$letter]);
        $this->follow($group, $daysLater);
        $this->member($group, 'موظف '.$letter);

        return $group;
    }

    protected function member(WorkGroup $group, string $name, ?CarbonImmutable $joined = null): Employee
    {
        $employee = Employee::factory()->create([
            'full_name' => $name,
            'status' => EmployeeStatus::Active,
            'work_type' => WorkType::Shift,
            'start_date' => null,
        ]);
        app(GroupMembership::class)->assign($employee, $group, $joined ?? $this->start());

        return $employee;
    }

    /** @return list<WorkGroup> Five groups, each a day behind the one before it, so every step has a group. */
    protected function fiveGroups(): array
    {
        return array_map(
            fn (string $letter, int $daysLater): WorkGroup => $this->group($letter, $daysLater),
            ['أ', 'ب', 'ج', 'د', 'هـ'],
            range(0, 4),
        );
    }

    protected function generate(WorkGroup $group, int $days = 5): Roster
    {
        return app(RosterGenerator::class)->generate($group, $this->start(), $this->start()->addDays($days - 1), $this->admin);
    }

    /** @return list<Roster> The five groups' drafts for the first days. */
    protected function draftRosters(int $days = 5): array
    {
        $this->fiveGroups();

        return app(RosterGenerator::class)->generateAll($this->start(), $this->start()->addDays($days - 1), $this->admin)['rosters'];
    }

    /** @return list<Roster> The same, approved. */
    protected function publishedRosters(int $days = 5): array
    {
        $rosters = $this->draftRosters($days);

        foreach ($rosters as $roster) {
            app(RosterApprover::class)->approve($roster->latestVersion(), $this->admin, 'اعتماد');
        }

        return $rosters;
    }

    protected function employee(string $name): Employee
    {
        return Employee::query()->where('full_name', $name)->firstOrFail();
    }

    /** Someone's entry on the newest version of a roster, or null when they are not on it that day. */
    protected function findEntry(Roster $roster, string $name, int $offset = 0): ?RosterEntry
    {
        return $roster->latestVersion()->entries()
            ->whereDate('work_date', $this->date($offset))
            ->whereHas('employee', fn ($employees) => $employees->where('full_name', $name))
            ->first();
    }

    protected function entry(Roster $roster, string $name, int $offset = 0): RosterEntry
    {
        return $this->findEntry($roster, $name, $offset) ?? $this->fail("{$name} has no entry on day {$offset}.");
    }

    protected function approveLeave(Employee $employee, string $type, int $from, int $to): LeaveRequest
    {
        $attachments = LeaveType::query()->where('code', $type)->value('requires_attachment')
            ? [['path' => 'leave-attachments/report.pdf', 'name' => 'report.pdf']]
            : [];

        $request = app(LeaveRequests::class)->submit(
            $employee,
            LeaveType::query()->where('code', $type)->firstOrFail(),
            $this->start()->addDays($from),
            $this->start()->addDays($to),
            null,
            $this->admin,
            $attachments,
        );

        return app(LeaveRequests::class)->approve($request, $this->admin, 'استثناء');
    }
}
