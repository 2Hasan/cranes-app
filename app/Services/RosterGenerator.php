<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\EmployeeGroupAssignment;
use App\Models\EmployeePatternOverride;
use App\Models\LeaveRequest;
use App\Models\PatternStep;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Builds a draft roster for one group and period from the patterns in force each day.
 */
class RosterGenerator
{
    private const MAX_DAYS = 62;

    private const CHUNK_SIZE = 500;

    public function __construct(
        private PatternResolver $resolver,
        private AuditLogger $audit,
    ) {}

    public function generate(WorkGroup $group, CarbonImmutable $from, CarbonImmutable $to, ?User $by = null): Roster
    {
        $this->refuseBadPeriod($from, $to);

        $approvedOverlap = Roster::query()
            ->where('work_group_id', $group->getKey())
            ->whereDate('period_start', '<=', $to->toDateString())
            ->whereDate('period_end', '>=', $from->toDateString())
            ->whereHas('versions', fn ($versions) => $versions->where('status', RosterVersion::STATUS_APPROVED))
            ->exists();

        if ($approvedOverlap) {
            throw ValidationException::withMessages([
                'period_start' => 'يوجد جدول معتمد يتداخل مع هذه الفترة. لا يُنشأ جدول مسودة فوقه.',
            ]);
        }

        $shifts = $this->plannedShifts($group, $from, $to);

        return DB::transaction(function () use ($group, $from, $to, $by, $shifts): Roster {
            $roster = Roster::query()->create([
                'work_group_id' => $group->getKey(),
                'period_start' => $from->toDateString(),
                'period_end' => $to->toDateString(),
                'created_by' => $by?->getKey(),
            ]);

            $version = RosterVersion::query()->create([
                'roster_id' => $roster->getKey(),
                'version_no' => 1,
                'status' => RosterVersion::STATUS_DRAFT,
                'created_by' => $by?->getKey(),
            ]);

            $this->insert($version, $shifts, $from, $to);

            app(CallSigns::class)->plan($version);

            $this->audit->record(
                action: 'roster.generate',
                subject: $roster,
                after: ['group' => $group->name, 'period' => [$from->toDateString(), $to->toDateString()], 'entries' => count($shifts)],
            );

            return $roster;
        });
    }

    /**
     * Adds to a draft the people and days it lacks, from the patterns, and changes nothing that is already on it.
     *
     * @return int How many shifts were added.
     */
    public function addMissing(RosterVersion $version, ?Employee $only = null): int
    {
        if ($version->isApproved()) {
            return 0;
        }

        $roster = $version->roster;
        $shifts = $this->missing($version, $only);

        if ($shifts !== []) {
            DB::transaction(function () use ($version, $roster, $shifts): void {
                $this->insert($version, $shifts, CarbonImmutable::instance($roster->period_start), CarbonImmutable::instance($roster->period_end));

                app(CallSigns::class)->plan($version, onlyMissing: true);

                $this->audit->record(action: 'roster.add_names', subject: $roster, after: ['entries' => count($shifts)]);
            });
        }

        return count($shifts);
    }

    /** Whether the patterns give someone days that a version does not have yet. */
    public function lacks(RosterVersion $version, ?Employee $only = null): bool
    {
        return $this->missing($version, $only) !== [];
    }

    /**
     * The first shift a group's pattern would give someone from a day on, before they are in the group. A day of their
     * approved leave is passed over. Their own pattern counts only when they keep it.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable, code: string, label: string, date: string}|null
     */
    public function firstShiftIn(WorkGroup $group, Employee $employee, CarbonImmutable $from, bool $keepsOwnPattern): ?array
    {
        $groupPatterns = $this->resolver->patternsOf($group->getKey());

        if ($groupPatterns->isEmpty()) {
            return null;
        }

        $overrides = EmployeePatternOverride::query()
            ->where('employee_id', $employee->getKey())
            ->when(! $keepsOwnPattern, fn ($query) => $query->whereDate('starts_on', '>=', $from->toDateString()))
            ->with('version.steps.shiftType')
            ->get();
        $to = $from->addDays(self::MAX_DAYS);
        $leaves = $this->approvedLeaves([$employee->getKey()], $from, $to)->get($employee->getKey(), collect());

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $step = $this->resolver->plannedStepOn($day, $groupPatterns, $overrides);

            if ($step === null || $step->isOff() || $this->isOnLeave($leaves, $day)) {
                continue;
            }

            $start = CarbonImmutable::parse($day->toDateString().' '.$step->shiftType->starts_at);

            return [
                'start' => $start,
                'end' => $start->addMinutes($step->shiftType->durationMinutes()),
                'code' => $step->shiftType->code,
                'label' => $step->shiftType->name,
                'date' => $day->toDateString(),
            ];
        }

        return null;
    }

    /** @return list<array{0: int, 1: CarbonImmutable, 2: PatternStep}> The planned days that a version does not have. */
    private function missing(RosterVersion $version, ?Employee $only): array
    {
        $roster = $version->roster()->with('group')->firstOrFail();

        $there = $version->entries()->get(['employee_id', 'work_date'])
            ->mapWithKeys(fn (RosterEntry $entry): array => [$entry->employee_id.'|'.$entry->work_date->toDateString() => true]);

        return array_values(array_filter(
            $this->plannedShifts($roster->group, CarbonImmutable::instance($roster->period_start), CarbonImmutable::instance($roster->period_end), $only),
            fn (array $shift): bool => ! $there->has($shift[0].'|'.$shift[1]->toDateString()),
        ));
    }

    /**
     * Writes the planned shifts on a version. A leave approved before then is on it from the start, keeping the
     * planned shift.
     *
     * @param  list<array{0: int, 1: CarbonImmutable, 2: PatternStep}>  $shifts
     */
    private function insert(RosterVersion $version, array $shifts, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $leaves = $this->approvedLeaves(array_column($shifts, 0), $from, $to);

        $rows = array_map(function (array $shift) use ($version, $leaves): array {
            $row = $this->row($version, ...$shift);
            [$employeeId, $day] = $shift;

            if ($row['status'] === RosterEntry::STATUS_SCHEDULED && $this->isOnLeave($leaves->get($employeeId, collect()), $day)) {
                $row['status'] = RosterEntry::STATUS_LEAVE;
            }

            return $row;
        }, $shifts);

        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            RosterEntry::query()->insert($chunk);
        }
    }

    /**
     * Makes the roster of a period for every active group together. The days that already have a roster are left out of
     * it. A group that has this very period keeps it, and a draft gets the people it lacks. With $replaceDrafts, the
     * drafts inside the period that were never approved are deleted first and made again. A group that cannot have one
     * is left out with the reason, and the rest are still made.
     *
     * @return array{rosters: list<Roster>, created: int, added: int, skipped: array<string, string>}
     */
    public function generateAll(CarbonImmutable $from, CarbonImmutable $to, ?User $by = null, bool $replaceDrafts = false): array
    {
        $this->refuseBadPeriod($from, $to);

        $rosters = [];
        $skipped = [];
        $created = 0;
        $added = 0;

        foreach ($this->largestFirst($from, $to) as $group) {
            $replaced = $replaceDrafts && $by !== null ? $this->draftsInside($group, $from, $to) : new EloquentCollection;
            $kept = Roster::query()
                ->where('work_group_id', $group->getKey())
                ->whereDate('period_start', $from->toDateString())
                ->whereDate('period_end', $to->toDateString())
                ->whereKeyNot($replaced->modelKeys())
                ->first()
                ?->inUse();

            if ($kept !== null) {
                $rosters[] = $kept;
                $latest = $kept->latestVersion();

                if ($latest->isApproved()) {
                    $skipped[$group->name] = 'لها جدول معتمد لنفس الفترة، ولم يتغير.';

                    continue;
                }

                try {
                    $new = $this->addMissing($latest);
                } catch (ValidationException $exception) {
                    $skipped[$group->name] = collect($exception->errors())->flatten()->implode(' ');

                    continue;
                }

                $added += $new;

                if ($new === 0) {
                    $skipped[$group->name] = 'لها مسودة لنفس الفترة، ولم تتغير.';
                }

                continue;
            }

            try {
                // Among all groups, one that would get an empty roster is left out and named.
                if ($this->plannedShifts($group, $from, $to) === []) {
                    $skipped[$group->name] = 'لا أسماء في هذه الفترة. تأكد أن للمجموعة أعضاء، وأن انضمامهم ليس بعد الفترة.';

                    continue;
                }

                $made = DB::transaction(function () use ($replaced, $group, $from, $to, $by): array {
                    foreach ($replaced as $old) {
                        app(RosterVersioner::class)->deleteDraft($old, $by);
                    }

                    return $this->fillMissing($group, $from, $to, $by);
                });
            } catch (ValidationException $exception) {
                $skipped[$group->name] = collect($exception->errors())->flatten()->implode(' ');

                continue;
            }

            $rosters = [...$rosters, ...$made];
            $created += count($made);
        }

        return ['rosters' => $rosters, 'created' => $created, 'added' => $added, 'skipped' => $skipped];
    }

    /**
     * The active groups by how many members they have in a period. Whoever joins a larger group on its shift is planned
     * after it, and has an extra call sign.
     *
     * @return EloquentCollection<int, WorkGroup>
     */
    private function largestFirst(CarbonImmutable $from, CarbonImmutable $to): EloquentCollection
    {
        return WorkGroup::query()
            ->where('is_active', true)
            ->withCount(['assignments as members' => fn ($members) => $members
                ->whereHas('employee')
                ->whereDate('starts_on', '<=', $to->toDateString())
                ->where(fn ($open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from->toDateString()))])
            ->orderByDesc('members')
            ->orderBy('name')
            ->get();
    }

    /**
     * Brings the roster of a period up to date with the groups: a group added since joins it, and so does everyone it
     * lacks. On an approved roster the new names wait for approval, as any other change to it does.
     *
     * @return array{names: list<string>, skipped: array<string, string>} Who was added, and the groups left out.
     */
    public function updateNames(Roster $roster, User $by): array
    {
        $from = CarbonImmutable::instance($roster->period_start);
        $to = CarbonImmutable::instance($roster->period_end);
        $period = new RosterPeriod($roster);
        $before = $this->namesOn($period);

        return DB::transaction(function () use ($from, $to, $by, $period, $before): array {
            app(GroupRotation::class)->placeNew($from, $to, $by);
            $result = $this->generateAll($from, $to, $by);

            foreach ($period->versions()->filter->isApproved() as $version) {
                if ($this->lacks($version)) {
                    $this->addMissing(app(RosterVersioner::class)->newDraft($version->roster, $by, 'إضافة أسماء إلى الجدول'));
                }
            }

            $withRoster = $period->rosters()->pluck('group.name');

            return [
                'names' => $this->namesOn($period)->diffKeys($before)->values()->all(),
                'skipped' => array_diff_key($result['skipped'], $withRoster->flip()->all()),
            ];
        });
    }

    /**
     * The active groups with members that have a day in a period with no roster of theirs, of this period or another.
     *
     * @return list<string>
     */
    public function groupsWithout(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return app(GroupRotation::class)->groups()
            ->filter(fn (WorkGroup $group): bool => $this->gaps($group, $from, $to) !== [])
            ->pluck('name')
            ->values()
            ->all();
    }

    /** @return Collection<int, string> Everyone on the newest versions of a period, by employee id. */
    private function namesOn(RosterPeriod $period): Collection
    {
        return Employee::withTrashed()
            ->whereIn('id', RosterEntry::query()->whereIn('roster_version_id', $period->versions()->pluck('id'))->select('employee_id'))
            ->orderBy('full_name')
            ->pluck('full_name', 'id');
    }

    /** @return EloquentCollection<int, Roster> The group's rosters inside the period that were never approved. */
    private function draftsInside(WorkGroup $group, CarbonImmutable $from, CarbonImmutable $to): EloquentCollection
    {
        return Roster::query()
            ->where('work_group_id', $group->getKey())
            ->whereDate('period_start', '>=', $from->toDateString())
            ->whereDate('period_end', '<=', $to->toDateString())
            ->whereDoesntHave('versions', fn ($versions) => $versions->where('status', RosterVersion::STATUS_APPROVED))
            ->get();
    }

    /**
     * The days of the roster's period that have nobody on them at all, because the members start later.
     *
     * @return list<string>
     */
    public function blankDays(Roster $roster): array
    {
        $covered = $roster->latestVersion()->entries()->get(['work_date'])
            ->map(fn (RosterEntry $entry): string => $entry->work_date->toDateString())
            ->flip();

        $blank = [];

        for ($day = CarbonImmutable::instance($roster->period_start); $day->lte($roster->period_end); $day = $day->addDay()) {
            if (! $covered->has($day->toDateString())) {
                $blank[] = $day->toDateString();
            }
        }

        return $blank;
    }

    /**
     * Builds drafts only for the days of the period that no roster of the group covers yet. Days that already
     * have a roster (draft or approved) are left alone, so nothing is planned twice.
     *
     * @return list<Roster>
     */
    public function fillMissing(WorkGroup $group, CarbonImmutable $from, CarbonImmutable $to, ?User $by = null): array
    {
        if ($to->lt($from)) {
            throw ValidationException::withMessages(['period_end' => 'تاريخ النهاية قبل تاريخ البداية.']);
        }

        $gaps = $this->gaps($group, $from, $to);

        if ($gaps === []) {
            throw ValidationException::withMessages(['period_start' => 'كل أيام هذه الفترة لها جدول بالفعل.']);
        }

        return DB::transaction(function () use ($group, $gaps, $by): array {
            $rosters = [];

            foreach ($gaps as [$gapFrom, $gapTo]) {
                for ($chunk = $gapFrom; $chunk->lte($gapTo); $chunk = $chunk->addDays(self::MAX_DAYS)) {
                    $chunkTo = $chunk->addDays(self::MAX_DAYS - 1)->min($gapTo);
                    $rosters[] = $this->generate($group, $chunk, $chunkTo, $by);
                }
            }

            return $rosters;
        });
    }

    /**
     * The runs of days in a period that no roster of the group covers.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function gaps(WorkGroup $group, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $coveredDays = [];

        $existing = Roster::query()
            ->where('work_group_id', $group->getKey())
            ->whereDate('period_start', '<=', $to->toDateString())
            ->whereDate('period_end', '>=', $from->toDateString())
            ->get(['period_start', 'period_end']);

        foreach ($existing as $roster) {
            $start = CarbonImmutable::instance($roster->period_start)->max($from);
            $end = CarbonImmutable::instance($roster->period_end)->min($to);

            for ($day = $start; $day->lte($end); $day = $day->addDay()) {
                $coveredDays[$day->toDateString()] = true;
            }
        }

        $gaps = [];
        $gapStart = null;

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            if (isset($coveredDays[$day->toDateString()])) {
                if ($gapStart !== null) {
                    $gaps[] = [$gapStart, $day->subDay()];
                    $gapStart = null;
                }

                continue;
            }

            $gapStart ??= $day;
        }

        if ($gapStart !== null) {
            $gaps[] = [$gapStart, $to];
        }

        return $gaps;
    }

    private function refuseBadPeriod(CarbonImmutable $from, CarbonImmutable $to): void
    {
        if ($to->lt($from)) {
            throw ValidationException::withMessages(['period_end' => 'تاريخ النهاية قبل تاريخ البداية.']);
        }

        if ($from->diffInDays($to) + 1 > self::MAX_DAYS) {
            throw ValidationException::withMessages(['period_end' => 'الفترة أطول من '.self::MAX_DAYS.' يوماً.']);
        }
    }

    /**
     * Who is on which step of a pattern, for every active member and day of the period.
     *
     * @return list<array{0: int, 1: CarbonImmutable, 2: PatternStep}>
     */
    private function plannedShifts(WorkGroup $group, CarbonImmutable $from, CarbonImmutable $to, ?Employee $only = null): array
    {
        $groupPatterns = $this->resolver->patternsOf($group->getKey());

        if ($groupPatterns->isEmpty()) {
            throw ValidationException::withMessages(['work_group_id' => 'لا يوجد نمط دوام لهذه المجموعة.']);
        }

        $assignments = EmployeeGroupAssignment::query()
            ->where('work_group_id', $group->getKey())
            ->when($only !== null, fn ($query) => $query->where('employee_id', $only->getKey()))
            // Someone in the group today counts for a period that is already over, too.
            ->whereDate('starts_on', '<=', $to->max(CarbonImmutable::today())->toDateString())
            ->where(fn ($open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from->toDateString()))
            // Someone deleted keeps their placement up to that day, and is on no new roster.
            ->whereHas('employee', fn ($employees) => $employees->where('status', EmployeeStatus::Active))
            ->with('employee')
            ->get();

        $shifts = [];

        foreach ($assignments as $assignment) {
            $overrides = EmployeePatternOverride::query()
                ->where('employee_id', $assignment->employee_id)
                ->with('version.steps.shiftType')
                ->get();

            $start = $this->firstDayOn($assignment, $from);
            $end = $assignment->ends_on !== null
                ? CarbonImmutable::instance($assignment->ends_on)->min($to)
                : $to;

            for ($day = $start; $day->lte($end); $day = $day->addDay()) {
                $step = $this->resolver->plannedStepOn($day, $groupPatterns, $overrides);

                if ($step !== null) {
                    $shifts[] = [$assignment->employee_id, $day, $step];
                }
            }
        }

        return $shifts;
    }

    /** @param  Collection<int, LeaveRequest>  $leaves */
    private function isOnLeave(Collection $leaves, CarbonImmutable $day): bool
    {
        return $leaves->contains(fn (LeaveRequest $leave): bool => $leave->starts_on->toDateString() <= $day->toDateString()
            && $leave->ends_on->toDateString() >= $day->toDateString());
    }

    /**
     * The first day of the period an assignment puts its employee on the roster. Someone already in their first group
     * is on it from the start of the period, or from the day they began work, because the assignment date only says
     * when they were entered. A move between groups, or a date still to come, counts from its own day.
     */
    private function firstDayOn(EmployeeGroupAssignment $assignment, CarbonImmutable $from): CarbonImmutable
    {
        $startsOn = CarbonImmutable::instance($assignment->starts_on);
        $ownDay = $startsOn->max($from);

        if ($startsOn->gt(CarbonImmutable::today()) || EmployeeGroupAssignment::query()
            ->where('employee_id', $assignment->employee_id)
            ->whereDate('starts_on', '<', $startsOn->toDateString())
            ->exists()) {
            return $ownDay;
        }

        $hired = $assignment->employee->start_date;

        return ($hired === null ? $from : CarbonImmutable::instance($hired)->max($from))->min($ownDay);
    }

    /**
     * @param  list<int>  $employeeIds
     * @return Collection<int, Collection<int, LeaveRequest>> Approved leaves in the period, by employee.
     */
    private function approvedLeaves(array $employeeIds, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return LeaveRequest::query()
            ->whereIn('employee_id', array_unique($employeeIds))
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_TAKEN])
            ->overlapping($from, $to)
            ->get()
            ->groupBy('employee_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(RosterVersion $version, int $employeeId, CarbonImmutable $day, PatternStep $step): array
    {
        $now = now();

        if ($step->isOff()) {
            return [
                'roster_version_id' => $version->getKey(),
                'employee_id' => $employeeId,
                'work_date' => $day->toDateString(),
                'shift_type_id' => null,
                'off_label' => $step->off_label,
                'status' => RosterEntry::STATUS_OFF,
                'source' => RosterEntry::SOURCE_PATTERN,
                'starts_at' => null,
                'ends_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $shift = $step->shiftType;
        $starts = CarbonImmutable::parse($day->toDateString().' '.$shift->starts_at);
        $ends = $starts->addMinutes($shift->durationMinutes());

        return [
            'roster_version_id' => $version->getKey(),
            'employee_id' => $employeeId,
            'work_date' => $day->toDateString(),
            'shift_type_id' => $shift->getKey(),
            'off_label' => null,
            'status' => RosterEntry::STATUS_SCHEDULED,
            'source' => RosterEntry::SOURCE_PATTERN,
            'starts_at' => $starts->toDateTimeString(),
            'ends_at' => $ends->toDateTimeString(),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
