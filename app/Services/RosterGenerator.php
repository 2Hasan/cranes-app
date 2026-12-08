<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Models\EmployeeGroupAssignment;
use App\Models\EmployeePatternOverride;
use App\Models\GroupPattern;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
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
        if ($to->lt($from)) {
            throw ValidationException::withMessages(['period_end' => 'تاريخ النهاية قبل تاريخ البداية.']);
        }

        if ($from->diffInDays($to) + 1 > self::MAX_DAYS) {
            throw ValidationException::withMessages(['period_end' => 'الفترة أطول من '.self::MAX_DAYS.' يوماً.']);
        }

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
            ->whereDate('starts_on', '<=', $to->toDateString())
            ->where(fn ($open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from->toDateString()))
            ->with('employee')
            ->get();

        return DB::transaction(function () use ($group, $from, $to, $by, $groupPatterns, $assignments): Roster {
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

            $rows = [];

            foreach ($assignments as $assignment) {
                if ($assignment->employee->status !== EmployeeStatus::Active) {
                    continue;
                }

                $overrides = EmployeePatternOverride::query()
                    ->where('employee_id', $assignment->employee_id)
                    ->with('version.steps.shiftType')
                    ->get();

                $start = CarbonImmutable::instance($assignment->starts_on)->max($from);
                $end = $assignment->ends_on !== null
                    ? CarbonImmutable::instance($assignment->ends_on)->min($to)
                    : $to;

                for ($day = $start; $day->lte($end); $day = $day->addDay()) {
                    $cycle = $this->resolver->cycleOn($day, $groupPatterns, $overrides);
                    $step = $cycle === null ? null : $this->resolver->stepOn($day, $cycle);

                    if ($step === null) {
                        continue;
                    }

                    $rows[] = $this->row($version, $assignment->employee_id, $day, $step);
                }
            }

            foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
                RosterEntry::query()->insert($chunk);
            }

            app(CallSigns::class)->plan($version);

            $this->audit->record(
                action: 'roster.generate',
                subject: $roster,
                after: ['group' => $group->name, 'period' => [$from->toDateString(), $to->toDateString()], 'entries' => count($rows)],
            );

            return $roster;
        });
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

    /**
     * @return array<string, mixed>
     */
    private function row(RosterVersion $version, int $employeeId, CarbonImmutable $day, $step): array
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
