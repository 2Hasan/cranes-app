<?php

namespace App\Services;

use App\Models\DayNote;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The tasks and notes under people's names on the day's sheet, one for each person and day. They belong to the person
 * and not to a roster version, so writing one changes no schedule and needs no approval, and it stays with the person
 * when their shift changes.
 */
class DayNotes
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * Gives the same note to each of these people, in place of the one they had that day.
     *
     * @param  list<int>  $employeeIds
     */
    public function write(CarbonImmutable $day, array $employeeIds, string $body, User $by): void
    {
        DB::transaction(function () use ($day, $employeeIds, $body, $by): void {
            $existing = $this->query($day, $day)->whereIn('employee_id', $employeeIds)->get()->keyBy('employee_id');

            foreach (array_unique($employeeIds) as $employeeId) {
                $note = $existing->get($employeeId) ?? new DayNote(['employee_id' => $employeeId, 'work_date' => $day->toDateString()]);
                $before = $note->exists ? ['body' => $note->body] : null;

                $note->fill(['body' => trim($body), 'created_by' => $by->getKey()])->save();

                $this->audit->record(
                    action: 'day_note.write',
                    subject: $note,
                    before: $before,
                    after: $before === null ? ['employee_id' => $employeeId, 'work_date' => $day->toDateString(), 'body' => $note->body] : ['body' => $note->body],
                );
            }
        });
    }

    /** @param  list<int>  $employeeIds */
    public function remove(CarbonImmutable $day, array $employeeIds): void
    {
        DB::transaction(function () use ($day, $employeeIds): void {
            foreach ($this->query($day, $day)->whereIn('employee_id', $employeeIds)->get() as $note) {
                $this->audit->record(
                    action: 'day_note.remove',
                    subject: $note,
                    before: ['employee_id' => $note->employee_id, 'work_date' => $day->toDateString(), 'body' => $note->body],
                );

                $note->delete();
            }
        });
    }

    /**
     * The notes these people have on a day.
     *
     * @param  list<int>  $employeeIds
     * @return Collection<int, string> By employee id.
     */
    public function of(CarbonImmutable $day, array $employeeIds): Collection
    {
        return $this->query($day, $day)->whereIn('employee_id', $employeeIds)->pluck('body', 'employee_id');
    }

    /** @return Collection<string, string> Every note between two dates, keyed as Schedule::key() writes them. */
    public function between(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $this->query($from, $to)->get(['employee_id', 'work_date', 'body'])
            ->mapWithKeys(fn (DayNote $note): array => [Schedule::key($note->employee_id, $note->work_date->toDateString()) => $note->body]);
    }

    /** @return Builder<DayNote> */
    private function query(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DayNote::query()
            ->whereDate('work_date', '>=', $from->toDateString())
            ->whereDate('work_date', '<=', $to->toDateString());
    }
}
