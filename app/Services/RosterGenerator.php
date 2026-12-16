<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Models\EmployeeGroupAssignment;
use App\Models\EmployeePatternOverride;
use App\Models\GroupPattern;
use App\Models\LeaveRequest;
use App\Models\PatternStep;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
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
    public function addMissing(RosterVersion $version): int
    {
        if ($version->isApproved()) {
            return 0;
        }

        $roster = $version->roster()->with('group')->firstOrFail();
        $from = CarbonImmutable::instance($roster->period_start);
        $to = CarbonImmutable::instance($roster->period_end);

        $there = $version->entries()->get(['employee_id', 'work_date'])
            ->mapWithKeys(fn (RosterEntry $entry): array => [$entry->employee_id.'|'.$entry->work_date->toDateString() => true]);

        $shifts = array_values(array_filter(
            $this->plannedShifts($roster->group, $from, $to),
            fn (array $shift): bool => ! $there->has($shift[0].'|'.$shift[1]->toDateString()),
        ));

        if ($shifts !== []) {
            DB::transaction(function () use ($version, $roster, $shifts, $from, $to): void {
                $this->insert($version, $shifts, $from, $to);

                app(CallSigns::class)->plan($version, onlyMissing: true);

                $this->audit->record(action: 'roster.add_names', subject: $roster, after: ['entries' => count($shifts)]);
            });
        }

        return count($shifts);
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

            if ($row['status'] === RosterEntry::STATUS_SCHEDULED && $leaves->get($employeeId, collect())->contains(
                fn (LeaveRequest $leave): bool => $leave->starts_on->toDateString() <= $day->toDateString()
                    && $leave->ends_on->toDateString() >= $day->toDateString(),
            )) {
                $row['status'] = RosterEntry::STATUS_LEAVE;
            }

            return $row;
        }, $shifts);

        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            RosterEntry::query()->insert($chunk);
        }
    }

    /**
     * Builds a draft for every active group. A group that cannot have one is left out with the reason, and the rest
     * are still made. A group that already has a roster for exactly this period keeps it, and a draft gets the people
     * it lacks, unless $replaceDrafts asks for one that was never approved to be deleted and made again.
     *
     * @return array{rosters: list<Roster>, created: int, added: int, skipped: array<string, string>}
     */
    public function generateAll(CarbonImmutable $from, CarbonImmutable $to, ?User $by = null, bool $fillMissing = false, bool $replaceDrafts = false): array
    {
        $this->refuseBadPeriod($from, $to);

        $rosters = [];
        $skipped = [];
        $created = 0;
        $added = 0;

        foreach (WorkGroup::query()->where('is_active', true)->orderBy('name')->get() as $group) {
            $existing = $fillMissing ? collect() : Roster::query()
                ->where('work_group_id', $group->getKey())
                ->whereDate('period_start', $from->toDateString())
                ->whereDate('period_end', $to->toDateString())
                ->with('versions')
                ->orderByDesc('id')
                ->get();
            $replaceable = $replaceDrafts && $by !== null && $existing->isNotEmpty()
                && ! $existing->contains(fn (Roster $roster): bool => $roster->versions->contains(fn (RosterVersion $version): bool => $version->isApproved()));

            if ($existing->isNotEmpty() && ! $replaceable) {
                $kept = $existing->first();
                $rosters[] = $kept;
                $latest = $kept->versions->sortBy('version_no')->last();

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
                    $skipped[$group->name] = 'لها مسودة لنفس الفترة، ولم تتغير. لإعادة إنشائها فعّل «احذف مسودات نفس الفترة».';
                }

                continue;
            }

            try {
                // Among all groups, one that would get an empty roster is left out and named.
                if ($this->plannedShifts($group, $from, $to) === []) {
                    $skipped[$group->name] = 'لا أسماء في هذه الفترة. تأكد أن للمجموعة أعضاء، وأن انضمامهم وتاريخ سريان نمطها ليسا بعد الفترة.';

                    continue;
                }

                $made = DB::transaction(function () use ($existing, $fillMissing, $group, $from, $to, $by): array {
                    foreach ($existing as $old) {
                        app(RosterVersioner::class)->deleteDraft($old, $by);
                    }

                    return $fillMissing
                        ? $this->fillMissing($group, $from, $to, $by)
                        : [$this->generate($group, $from, $to, $by)];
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
     * The days of the roster's period that have nobody on them at all, because members or the pattern start later.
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
    private function plannedShifts(WorkGroup $group, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $groupPatterns = GroupPattern::query()
            ->where('work_group_id', $group->getKey())
            ->with('version.steps.shiftType')
            ->orderBy('starts_on')
            ->get();

        if ($groupPatterns->isEmpty()) {
            throw ValidationException::withMessages(['work_group_id' => 'لا يوجد نمط دوام لهذه المجموعة.']);
        }

        $assignments = EmployeeGroupAssignment::query()
            ->where('work_group_id', $group->getKey())
            // Someone in the group today counts for a period that is already over, too.
            ->whereDate('starts_on', '<=', $to->max(CarbonImmutable::today())->toDateString())
            ->where(fn ($open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from->toDateString()))
            ->with('employee')
            ->get();

        // A group's first pattern, once in force, also fills the days before it: the group had no other one then.
        $firstPattern = $groupPatterns->first();
        $earlierDays = $firstPattern->starts_on->lte(CarbonImmutable::today())
            ? $this->resolver->cycleOn(CarbonImmutable::instance($firstPattern->starts_on), $groupPatterns, collect())
            : null;

        $shifts = [];

        foreach ($assignments as $assignment) {
            if ($assignment->employee->status !== EmployeeStatus::Active) {
                continue;
            }

            $overrides = EmployeePatternOverride::query()
                ->where('employee_id', $assignment->employee_id)
                ->with('version.steps.shiftType')
                ->get();

            $start = $this->firstDayOn($assignment, $from);
            $end = $assignment->ends_on !== null
                ? CarbonImmutable::instance($assignment->ends_on)->min($to)
                : $to;

            for ($day = $start; $day->lte($end); $day = $day->addDay()) {
                $cycle = $this->resolver->cycleOn($day, $groupPatterns, $overrides) ?? $earlierDays;
                $step = $cycle === null ? null : $this->resolver->stepOn($day, $cycle);

                if ($step !== null) {
                    $shifts[] = [$assignment->employee_id, $day, $step];
                }
            }
        }

        return $shifts;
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
