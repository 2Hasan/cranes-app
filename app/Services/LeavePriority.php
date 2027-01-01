<?php

namespace App\Services;

use App\Models\LeaveLedgerEntry;
use App\Models\LeaveType;
use App\Models\RosterEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Who on the roster of a day is owed a leave, in the order they should get it: those whose days off were cut, then those
 * with extra leave. More days come first, and between equals the one whose day off was cut first.
 */
class LeavePriority
{
    public function __construct(
        private Schedule $schedule,
        private CompensatoryDays $compensatory,
    ) {}

    /**
     * Those with no shift to be off from are last and cannot be chosen. A leave is taken from the compensatory days
     * while there are any.
     *
     * @param  list<int>  $versionIds  The versions on show that day.
     * @return Collection<int, array{employee_id: int, name: string, group: string, state: string, kind: string, can_take: bool, compensatory: int, extra: int, since: ?string, leave_type_id: int}>
     */
    public function on(CarbonImmutable $day, array $versionIds): Collection
    {
        $types = LeaveType::query()->owed()->pluck('id', 'code');
        $entries = $this->schedule->entries([$day->toDateString() => $versionIds])
            ->reject(fn (RosterEntry $entry): bool => $entry->employee->trashed())
            ->sortByDesc(fn (RosterEntry $entry): bool => $entry->isOnShift())
            ->unique('employee_id');
        $balances = $this->balances($types, $entries->pluck('employee_id')->all());
        $cutDays = $this->compensatory->cutDays($entries->pluck('employee_id')->all());

        return $entries
            ->map(function (RosterEntry $entry) use ($types, $balances, $cutDays): array {
                $daysOf = fn (string $code): int => $types->has($code) ? $balances[$entry->employee_id][$types[$code]] ?? 0 : 0;
                $compensatory = $daysOf(LeaveType::COMPENSATORY);

                return [
                    'employee_id' => $entry->employee_id,
                    'name' => $entry->employee->full_name,
                    'group' => $entry->version->roster->group->letter(),
                    'state' => $entry->stateLabel(),
                    'kind' => $entry->stateKey(),
                    'can_take' => $entry->isOnShift() && $entry->status === RosterEntry::STATUS_SCHEDULED,
                    'compensatory' => $compensatory,
                    'extra' => $daysOf(LeaveType::EXTRA),
                    'since' => $compensatory > 0 ? array_slice($cutDays[$entry->employee_id] ?? [], -$compensatory)[0] ?? null : null,
                    'leave_type_id' => (int) $types->get($compensatory > 0 ? LeaveType::COMPENSATORY : LeaveType::EXTRA),
                ];
            })
            ->filter(fn (array $row): bool => $row['compensatory'] > 0 || $row['extra'] > 0)
            ->sortBy([
                ['can_take', 'desc'],
                fn (array $a, array $b): int => max(0, $b['compensatory']) <=> max(0, $a['compensatory']),
                fn (array $a, array $b): int => ($a['since'] ?? '9999') <=> ($b['since'] ?? '9999'),
                ['extra', 'desc'],
                ['name', 'asc'],
            ])
            ->values();
    }

    /**
     * @param  Collection<string, int>  $types
     * @param  list<int>  $employeeIds
     * @return array<int, array<int, int>> The days left by employee and leave type.
     */
    private function balances(Collection $types, array $employeeIds): array
    {
        return LeaveLedgerEntry::query()
            ->whereIn('leave_type_id', $types->values())
            ->whereIn('employee_id', $employeeIds)
            ->toBase()
            ->selectRaw('employee_id, leave_type_id, sum(amount) as total')
            ->groupBy('employee_id', 'leave_type_id')
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $rows): array => $rows->mapWithKeys(fn (object $row): array => [(int) $row->leave_type_id => (int) $row->total])->all())
            ->all();
    }
}
