<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveType;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A day off that was given up for work adds a day to the compensatory leave when the schedule that says so is approved,
 * and the day is taken back when the day off is. A day counts once for each person, whichever roster holds the work.
 */
class CompensatoryDays
{
    private const KEY = 'rest-cut';

    public function __construct(
        private LeaveLedger $ledger,
        private AuditLogger $audit,
    ) {}

    /**
     * The entries among these that will add a day once they are approved.
     *
     * @param  Collection<int, RosterEntry>  $entries
     * @return Collection<int, RosterEntry>
     */
    public function due(Collection $entries): Collection
    {
        $worked = $entries->filter(fn (RosterEntry $entry): bool => $entry->earnsDayOff());
        $credited = $this->credited($worked->pluck('employee_id')->all());

        return $worked
            ->reject(fn (RosterEntry $entry): bool => ($credited[$this->dayOf($entry)]['amount'] ?? 0) > 0)
            ->values();
    }

    /**
     * What the approval of these versions adds.
     *
     * @param  iterable<RosterVersion>  $versions
     * @return Collection<int, RosterEntry>
     */
    public function dueIn(iterable $versions): Collection
    {
        return $this->due(RosterEntry::query()
            ->whereIn('roster_version_id', collect($versions)->map(fn (RosterVersion $version): int => $version->getKey()))
            ->earningDayOff()
            ->with('employee')
            ->orderBy('work_date')
            ->orderBy('id')
            ->get());
    }

    /**
     * Leaves people out before an approval, such as two who swapped their days by agreement. The schedules still say that
     * their day off was cut. They get nothing for the day later either, unless it is given back and cut again.
     *
     * @param  Collection<int, RosterEntry>  $entries
     */
    public function leaveOut(Collection $entries, ?string $reason = null): void
    {
        foreach ($entries as $entry) {
            $this->audit->record(
                action: 'roster.no_compensation',
                subject: $entry,
                before: ['own_day_off' => $entry->own_day_off],
                reason: $reason,
            );

            $entry->update(['earns_day_off' => false]);
        }
    }

    /** Brings the balances in line with a version that was just approved in place of another one of its roster. */
    public function settle(RosterVersion $version, ?RosterVersion $replaced, User $by): void
    {
        $this->settleDays([...($replaced === null ? [] : $this->workedIn($replaced)), ...$this->workedIn($version)], $by);
    }

    /**
     * The days off worked in a version that add a day, from a day on.
     *
     * @return array<string, string> The name of each day off by its person and date.
     */
    public function workedIn(RosterVersion $version, ?CarbonImmutable $from = null): array
    {
        return $version->entries()
            ->earningDayOff()
            ->when($from !== null, fn ($entries) => $entries->whereDate('work_date', '>=', $from->toDateString()))
            ->get()
            ->mapWithKeys(fn (RosterEntry $entry): array => [$this->dayOf($entry) => $entry->own_day_off])
            ->all();
    }

    /**
     * Adds each day that the published schedules say was worked and is not in the balance yet, and takes back each one
     * that is in the balance and no longer worked.
     *
     * @param  array<string, string>  $days  As workedIn() gives them.
     */
    public function settleDays(array $days, User $by): void
    {
        $type = LeaveType::query()->where('code', LeaveType::COMPENSATORY)->where('has_balance', true)->first();

        if ($days === [] || $type === null) {
            return;
        }

        $split = array_map(fn (string $day): array => explode(':', $day), array_keys($days));
        $employees = Employee::withTrashed()->findMany(array_unique(array_column($split, 0)))->keyBy('id');
        $credited = $this->credited($employees->keys()->all());
        $worked = RosterEntry::query()
            ->whereIn('roster_version_id', RosterVersion::publishedIds())
            ->whereIn('employee_id', $employees->keys())
            ->whereIn('work_date', array_unique(array_column($split, 1)))
            ->earningDayOff()
            ->get()
            ->mapWithKeys(fn (RosterEntry $entry): array => [$this->dayOf($entry) => true]);

        DB::transaction(function () use ($days, $type, $by, $employees, $credited, $worked): void {
            foreach ($days as $day => $dayOff) {
                [$employeeId, $date] = explode(':', $day);
                $isCredited = ($credited[$day]['amount'] ?? 0) > 0;

                if ($isCredited === $worked->has($day)) {
                    continue;
                }

                $this->ledger->post(
                    employee: $employees[$employeeId],
                    type: $type,
                    kind: LeaveLedgerEntry::KIND_REST_CREDIT,
                    amount: $isCredited ? -1 : 1,
                    key: implode(':', [self::KEY, $day, ($credited[$day]['count'] ?? 0) + 1]),
                    reason: ($isCredited ? 'إلغاء العمل يوم ' : 'العمل يوم ')
                        .CarbonImmutable::parse($date)->locale('ar')->translatedFormat('l').' '.CarbonImmutable::parse($date)->format('j/n/Y')
                        ." بدلاً من {$dayOff}",
                    by: $by,
                );
            }
        });
    }

    /**
     * The days off of these people that were cut and added to their balance, the earliest first.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, list<string>> The dates by employee.
     */
    public function cutDays(array $employeeIds): array
    {
        return collect($this->credited($employeeIds))
            ->filter(fn (array $day): bool => $day['amount'] > 0)
            ->keys()
            ->map(fn (string $day): array => explode(':', $day))
            ->sortBy(1)
            ->mapToGroups(fn (array $day): array => [(int) $day[0] => $day[1]])
            ->toArray();
    }

    /**
     * What the days already added come to, and how many entries each has.
     *
     * @param  list<int>  $employeeIds
     * @return array<string, array{amount: int, count: int}>
     */
    private function credited(array $employeeIds): array
    {
        return LeaveLedgerEntry::query()
            ->where('kind', LeaveLedgerEntry::KIND_REST_CREDIT)
            ->whereIn('employee_id', array_unique($employeeIds))
            ->get(['amount', 'idempotency_key'])
            ->groupBy(fn (LeaveLedgerEntry $entry): string => implode(':', array_slice(explode(':', $entry->idempotency_key), 1, 2)))
            ->map(fn (Collection $entries): array => ['amount' => (int) $entries->sum('amount'), 'count' => $entries->count()])
            ->all();
    }

    private function dayOf(RosterEntry $entry): string
    {
        return $entry->employee_id.':'.$entry->work_date->toDateString();
    }
}
