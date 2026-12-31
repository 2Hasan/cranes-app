<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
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
        private CallSigns $callSigns,
    ) {}

    /** With no shift the day is off, under $offLabel when the pattern names that day; null means rest. */
    public function setShift(RosterEntry $entry, ?ShiftType $shift, ?string $reason = null, ?string $offLabel = null): RosterEntry
    {
        $changed = $this->edit($entry->version, $entry->employee_id, $reason, 'roster.edit_shift', function () use ($entry, $shift, $reason, $offLabel): RosterEntry {
            $wasLeave = $entry->status === RosterEntry::STATUS_LEAVE;

            $this->applyShift($entry, $shift, $offLabel);

            // Someone on a day off inside their leave is on leave too, so being given a shift ends it as well.
            if ($wasLeave || $entry->isWorking()) {
                $this->cancelApprovedLeave($entry, $reason);
            }

            return $entry;
        });

        $this->callSigns->avoidClash($changed->refresh());

        return $changed;
    }

    /**
     * Swaps the shifts of two entries. Each entry keeps its own employee and date. The two can be in the rosters of two
     * groups, but not in two versions of the same roster.
     */
    public function swap(RosterEntry $first, RosterEntry $second, ?string $reason = null): void
    {
        if ($first->roster_version_id !== $second->roster_version_id && $first->version->roster_id === $second->version->roster_id) {
            throw ValidationException::withMessages(['swap' => 'لا يمكن تبديل نوبات من نسختين مختلفتين للجدول نفسه.']);
        }

        $this->edit([$first->version, $second->version], [$first->employee_id, $second->employee_id], $reason, 'roster.swap', function () use ($first, $second, $reason): void {
            $firstShift = $first->shiftType;
            $secondShift = $second->shiftType;
            $firstWasLeave = $first->status === RosterEntry::STATUS_LEAVE;
            $secondWasLeave = $second->status === RosterEntry::STATUS_LEAVE;
            $firstOffLabel = $first->off_label;
            $secondOffLabel = $second->off_label;
            $ownDaysOff = array_map(fn (RosterEntry $entry): array => [
                'own_day_off' => $entry->ownDayOff(),
                'earns_day_off' => $entry->earns_day_off,
            ], [$first, $second]);

            $this->applyShift($first, $secondShift, $secondOffLabel);
            $this->applyShift($second, $firstShift, $firstOffLabel);

            // Someone who swaps two of their own days takes the day off with them and has lost none.
            if ($first->employee_id === $second->employee_id) {
                $first->update($ownDaysOff[1]);
                $second->update($ownDaysOff[0]);
            }

            if ($firstWasLeave || $first->isWorking()) {
                $this->cancelApprovedLeave($first, $reason);
            }

            if ($secondWasLeave || $second->isWorking()) {
                $this->cancelApprovedLeave($second, $reason);
            }
        });

        $this->callSigns->avoidClash($first->refresh());
        $this->callSigns->avoidClash($second->refresh());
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
     * The shift of an entry as it stands, for restore() to put back.
     *
     * @return array{id: int, shift_type_id: ?int, call_sign_id: ?int, off_label: ?string, own_day_off: ?string, earns_day_off: bool, status: string, source: ?string, starts_at: ?string, ends_at: ?string}
     */
    public function snapshot(RosterEntry $entry): array
    {
        return [
            'id' => $entry->getKey(),
            'shift_type_id' => $entry->shift_type_id,
            'call_sign_id' => $entry->call_sign_id,
            'off_label' => $entry->off_label,
            'own_day_off' => $entry->own_day_off,
            'earns_day_off' => $entry->earns_day_off,
            'status' => $entry->status,
            'source' => $entry->source,
            'starts_at' => $entry->starts_at?->toDateTimeString(),
            'ends_at' => $entry->ends_at?->toDateTimeString(),
        ];
    }

    /**
     * Puts entries back to their snapshots, under the same rules as any other edit.
     *
     * @param  list<array{id: int, shift_type_id: ?int, call_sign_id: ?int, off_label: ?string, own_day_off: ?string, earns_day_off: bool, status: string, source: ?string, starts_at: ?string, ends_at: ?string}>  $snapshots
     */
    public function restore(array $snapshots, ?string $reason = null): void
    {
        $entries = RosterEntry::query()->with('version')->findMany(array_column($snapshots, 'id'))->keyBy('id');

        if ($entries->count() !== count($snapshots)) {
            throw ValidationException::withMessages(['swap' => 'تغيّر الجدول بعد التبديل، فلا يمكن التراجع عنه.']);
        }

        $this->edit($entries->pluck('version')->all(), $entries->pluck('employee_id')->all(), $reason, 'roster.undo_swap', function () use ($entries, $snapshots): void {
            foreach ($snapshots as $snapshot) {
                $entries[$snapshot['id']]->fill(Arr::except($snapshot, 'id'))->save();
            }
        });

        // Someone left without a sign may have been given one of these in the meantime.
        foreach ($entries as $entry) {
            $this->callSigns->avoidClash($entry->refresh(), keeps: true);
        }
    }

    /**
     * @param  RosterVersion|list<RosterVersion>  $versions  Every version the change writes to.
     * @param  int|list<int>  $employeeIds  Every employee whose shifts the change can affect.
     * @param  callable(): mixed  $change
     */
    private function edit(RosterVersion|array $versions, int|array $employeeIds, ?string $reason, string $action, callable $change): mixed
    {
        $versions = collect(is_array($versions) ? $versions : [$versions])
            ->unique(fn (RosterVersion $version): int => $version->getKey());

        if ($versions->contains(fn (RosterVersion $version): bool => $version->isApproved())) {
            throw ValidationException::withMessages(['version' => 'الجدول معتمد. التعديل يتم بإنشاء نسخة جديدة.']);
        }

        return DB::transaction(function () use ($versions, $employeeIds, $reason, $action, $change): mixed {
            $shifts = $versions->map(fn (RosterVersion $version): Collection => $this->callSigns->shiftsOn($version));

            $result = $change();

            $employeeEntries = RosterEntry::query()
                ->whereIn('roster_version_id', $versions->map(fn (RosterVersion $version): int => $version->getKey()))
                ->whereIn('employee_id', (array) $employeeIds)
                ->working()
                ->with(['employee', 'shiftType'])
                ->get();

            $findings = $this->checker->restFindings($employeeEntries);

            if ($this->rules->hasBlock($findings)) {
                $messages = collect($findings)
                    ->where('severity', RestRuleEngine::SEVERITY_BLOCK)
                    ->map(fn (array $finding): string => $finding['employee'].' يوم '.CarbonImmutable::parse($finding['date'])->format('j/n').': '.$finding['message'])
                    ->values()
                    ->all();

                throw ValidationException::withMessages(['rest' => $messages]);
            }

            if ($findings !== [] && blank($reason)) {
                throw ValidationException::withMessages([
                    'reason' => 'هذا التعديل يخالف قاعدة تحذيرية. اكتب سبب التجاوز.',
                ]);
            }

            foreach ($versions as $index => $version) {
                $this->callSigns->planChanged($version, $shifts[$index]);

                if ($findings !== []) {
                    $this->audit->record(
                        action: 'roster.rest_override',
                        subject: $version,
                        after: ['findings' => $findings],
                        reason: $reason,
                    );
                }

                $this->audit->record(action: $action, subject: $version, reason: $reason);
            }

            return $result;
        });
    }

    /**
     * A leave day that is given a shift, or cleared, is no longer leave: the approved leave that covers it is cancelled,
     * which gives its balance back and releases the other days of that leave in the roster.
     */
    private function cancelApprovedLeave(RosterEntry $entry, ?string $reason): void
    {
        $request = LeaveRequest::query()
            ->where('employee_id', $entry->employee_id)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('starts_on', '<=', $entry->work_date->toDateString())
            ->whereDate('ends_on', '>=', $entry->work_date->toDateString())
            ->first();

        if ($request === null) {
            return;
        }

        $by = auth()->user();

        if ($by === null) {
            throw ValidationException::withMessages(['leave' => 'لا يمكن إلغاء الإجازة بدون مستخدم.']);
        }

        app(LeaveRequests::class)->cancel(
            $request,
            $by,
            'أُلغيت لتعيين صاحبها على نوبة في الجدول'.(filled($reason) ? ': '.$reason : ''),
        );
    }

    private function applyShift(RosterEntry $entry, ?ShiftType $shift, ?string $offLabel = null): void
    {
        $entry->own_day_off = $entry->ownDayOff();

        if ($shift === null) {
            $entry->fill([
                'shift_type_id' => null,
                'off_label' => $offLabel,
                'earns_day_off' => true,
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
