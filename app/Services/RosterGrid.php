<?php

namespace App\Services;

use App\Models\RosterEntry;
use Illuminate\Support\Collection;

/**
 * A period of all the groups together: one line for each person and a column for each day, one group after the other.
 * The roster page, its PDF and its Excel file all show this one.
 */
class RosterGrid
{
    public function __construct(private Schedule $schedule) {}

    /**
     * Each group also gets one line saying what it does on each day.
     *
     * @param  array<string, list<int>>  $versionIds  The versions on show, by date.
     * @return array{dates: list<string>, groups: list<array{name: string, letter: string, summary: list<array{label: string, short: string, kind: string}|null>, rows: list<array{employee_id: int, name: string, number: string, cells: list<array{entry_id: int, date: string, label: string, short: string, kind: string, cover: bool, cut: ?string}|null>}>}>}
     */
    public function build(array $versionIds): array
    {
        $dates = array_keys($versionIds);

        $groups = $this->schedule->entries($versionIds)
            ->groupBy(fn (RosterEntry $entry): string => $entry->version->roster->group->name)
            ->sortKeys()
            ->map(fn (Collection $entries, string $name): array => [
                'name' => $name,
                'letter' => $entries->first()->version->roster->group->letter(),
                'summary' => $this->summary($entries, $dates),
                'rows' => $entries
                    ->groupBy('employee_id')
                    ->map(fn (Collection $own): array => $this->row($own, $dates))
                    ->sortBy('name')
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();

        return ['dates' => $dates, 'groups' => $groups];
    }

    /**
     * @param  Collection<int, RosterEntry>  $entries  One person's entries.
     * @param  list<string>  $dates
     * @return array<string, mixed>
     */
    private function row(Collection $entries, array $dates): array
    {
        $employee = $entries->first()->employee;
        $byDate = $entries->keyBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString());

        return [
            'employee_id' => $employee->getKey(),
            'name' => $employee->full_name,
            'number' => $employee->employee_number,
            'cells' => array_map(fn (string $date): ?array => $byDate->has($date) ? [
                'entry_id' => $byDate[$date]->getKey(),
                'date' => $date,
                ...$this->state($byDate[$date]),
                'cover' => $byDate[$date]->status === RosterEntry::STATUS_COVER,
                'cut' => $byDate[$date]->cutLabel(),
            ] : null, $dates),
        ];
    }

    /**
     * What a group does on each day: the state most of its people have, leaving out those away.
     *
     * @param  Collection<int, RosterEntry>  $entries  One group's entries.
     * @param  list<string>  $dates
     * @return list<array{label: string, short: string, kind: string}|null>
     */
    private function summary(Collection $entries, array $dates): array
    {
        $present = $entries
            ->reject(fn (RosterEntry $entry): bool => $entry->isOnLeave() || $entry->status === RosterEntry::STATUS_ABSENT)
            ->groupBy(fn (RosterEntry $entry): string => $entry->work_date->toDateString());

        return array_map(function (string $date) use ($present): ?array {
            $most = $present->get($date, collect())
                ->groupBy(fn (RosterEntry $entry): string => $entry->stateLabel())
                ->sortByDesc(fn (Collection $alike): int => $alike->count())
                ->first();

            return $most === null ? null : $this->state($most->first());
        }, $dates);
    }

    /** @return array{label: string, short: string, kind: string} */
    private function state(RosterEntry $entry): array
    {
        return ['label' => $entry->stateLabel(), 'short' => $entry->stateShort(), 'kind' => $entry->stateKey()];
    }
}
