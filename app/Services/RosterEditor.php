<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manual edits on a draft roster. Approved versions are never edited here; that is the job of a new version.
 * Every edit runs the rest rules for the affected employee and is rolled back when a block is found.
 * A warning needs a written reason, which is recorded in the audit log.
 */
class RosterEditor
{
    public function __construct(
        private RestRuleEngine $rules,
        private RosterChecker $checker,
        private AuditLogger $audit,
    ) {}

    public function setShift(RosterEntry $entry, ?ShiftType $shift, ?string $reason = null): RosterEntry
    {
        return $this->edit($entry->version, $entry->employee_id, $reason, 'roster.edit_shift', function () use ($entry, $shift): RosterEntry {
            $this->applyShift($entry, $shift);

            return $entry;
        });
    }

    /** Swaps the shifts of two entries. Each entry keeps its own employee and date. */
    public function swap(RosterEntry $first, RosterEntry $second, ?string $reason = null): void
    {
        if ($first->roster_version_id !== $second->roster_version_id) {
            throw ValidationException::withMessages(['swap' => 'لا يمكن تبديل نوبات من جدولين مختلفين.']);
        }

        $this->edit($first->version, [$first->employee_id, $second->employee_id], $reason, 'roster.swap', function () use ($first, $second): void {
            $firstShift = $first->shiftType;
            $secondShift = $second->shiftType;

            $this->applyShift($first, $secondShift);
            $this->applyShift($second, $firstShift);
        });
    }

    public function add(RosterVersion $version, Employee $employee, CarbonImmutable $day, ?ShiftType $shift, ?string $reason = null): RosterEntry
    {
        return $this->edit($version, $employee->getKey(), $reason, 'roster.add_entry', function () use ($version, $employee, $day, $shift): RosterEntry {
            $entry = new RosterEntry([
                'roster_version_id' => $version->getKey(),
                'employee_id' => $employee->getKey(),
                'work_date' => $day->toDateString(),
                'source' => RosterEntry::SOURCE_MANUAL,
            ]);
            $entry->save();

            $this->applyShift($entry, $shift);

            return $entry;
        });
    }

    public function remove(RosterEntry $entry, ?string $reason = null): void
    {
        $this->edit($entry->version, $entry->employee_id, $reason, 'roster.remove_entry', function () use ($entry): void {
            $entry->delete();
        });
    }

    /**
     * @param  callable(): mixed  $change
     */
    /**
     * @param  int|list<int>  $employeeIds  Every employee whose shifts the change can affect.
     * @param  callable(): mixed  $change
     */
    private function edit(RosterVersion $version, int|array $employeeIds, ?string $reason, string $action, callable $change): mixed
    {
        if ($version->isApproved()) {
            throw ValidationException::withMessages(['version' => 'الجدول معتمد. التعديل يتم بإنشاء نسخة جديدة.']);
        }

        return DB::transaction(function () use ($version, $employeeIds, $reason, $action, $change): mixed {
            $result = $change();

            $employeeEntries = RosterEntry::query()
                ->where('roster_version_id', $version->getKey())
                ->whereIn('employee_id', (array) $employeeIds)
                ->working()
                ->with(['employee', 'shiftType'])
                ->get();

            $findings = $this->checker->restFindings($employeeEntries);

            if ($this->rules->hasBlock($findings)) {
                $messages = collect($findings)->where('severity', RestRuleEngine::SEVERITY_BLOCK)->pluck('message')->all();

                throw ValidationException::withMessages(['rest' => $messages]);
            }

            if ($findings !== [] && blank($reason)) {
                throw ValidationException::withMessages([
                    'reason' => 'هذا التعديل يخالف قاعدة تحذيرية. اكتب سبب التجاوز.',
                ]);
            }

            if ($findings !== []) {
                $this->audit->record(
                    action: 'roster.rest_override',
                    subject: $version,
                    after: ['findings' => $findings],
                    reason: $reason,
                );
            }

            $this->audit->record(action: $action, subject: $version, reason: $reason);

            return $result;
        });
    }

    private function applyShift(RosterEntry $entry, ?ShiftType $shift): void
    {
        if ($shift === null) {
            $entry->fill([
                'shift_type_id' => null,
                'status' => RosterEntry::STATUS_OFF,
                'starts_at' => null,
                'ends_at' => null,
                'source' => RosterEntry::SOURCE_MANUAL,
            ])->save();

            return;
        }

        $starts = CarbonImmutable::parse($entry->work_date->toDateString().' '.$shift->starts_at);

        $entry->fill([
            'shift_type_id' => $shift->getKey(),
            'off_label' => null,
            'status' => RosterEntry::STATUS_SCHEDULED,
            'starts_at' => $starts->toDateTimeString(),
            'ends_at' => $starts->addMinutes($shift->durationMinutes())->toDateTimeString(),
            'source' => RosterEntry::SOURCE_MANUAL,
        ])->save();
    }
}
