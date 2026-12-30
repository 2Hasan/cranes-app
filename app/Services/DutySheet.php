<?php

namespace App\Services;

use App\Models\RosterEntry;
use Carbon\CarbonImmutable;

/**
 * The duties of a day, from the published schedule: who works each shift with their number, rank, phone and system
 * username, and the vehicle and street of their call sign. Those away are not on it.
 */
class DutySheet
{
    public function __construct(private DailySheet $sheet) {}

    /**
     * @return list<array{
     *     date: string, weekday: string, has_roster: bool,
     *     shifts: list<array{name: string, people: list<array{number: string, rank: string, name: string, phone: string, username: string, vehicle: string, street: string, note: ?string}>}>
     * }>
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $sheets = collect($this->sheet->between($from, $to));
        $entries = RosterEntry::query()
            ->with(['employee', 'callSign'])
            ->findMany($sheets->pluck('shifts')->flatten(1)->pluck('people')->flatten(1)->pluck('entry_id'))
            ->keyBy('id');

        return $sheets->map(fn (array $sheet): array => [
            'date' => $sheet['date'],
            'weekday' => $sheet['weekday'],
            'has_roster' => $sheet['has_roster'],
            'shifts' => array_map(fn (array $shift): array => [
                'name' => $shift['name'],
                'people' => array_map(fn (array $cell): array => $this->person($entries[$cell['entry_id']], $cell['note']), $shift['people']),
            ], $sheet['shifts']),
        ])->all();
    }

    /** @return array{number: string, rank: string, name: string, phone: string, username: string, vehicle: string, street: string, note: ?string} */
    private function person(RosterEntry $entry, ?string $note): array
    {
        return [
            'number' => $entry->employee->employee_number,
            'rank' => (string) $entry->employee->job_title,
            'name' => $entry->employee->full_name,
            'phone' => (string) $entry->employee->phone,
            'username' => (string) $entry->employee->system_username,
            'vehicle' => (string) $entry->callSign?->vehicle,
            'street' => (string) $entry->callSign?->street,
            'note' => $note,
        ];
    }
}
