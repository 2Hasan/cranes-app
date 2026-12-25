<?php

namespace App\Services;

use App\Models\GroupPattern;
use App\Models\Pattern;
use App\Models\PatternStep;
use App\Models\PatternVersion;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Places the groups on one cycle, each on its own step on a first day, so creating the rosters of all groups needs no
 * pattern set up on each group by hand. A place is a step number of the cycle, counted from 1.
 */
class GroupRotation
{
    /** The choice that stands for day, first night, last night, rest, off when no saved pattern has those steps. */
    public const STANDARD = 'standard';

    private const STANDARD_NAME = 'دورة النوبات الخماسية';

    public function __construct(
        private PatternAssignments $assignments,
        private AuditLogger $audit,
    ) {}

    /**
     * The groups that take a place: the active ones with a member now or later.
     *
     * @return Collection<int, WorkGroup>
     */
    public function groups(): Collection
    {
        $today = now()->toDateString();

        return WorkGroup::query()
            ->where('is_active', true)
            ->whereHas('assignments', fn ($members) => $members->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->orderBy('name')
            ->get();
    }

    /** @return array<int|string, string> The cycles to choose from, by pattern version id. */
    public function cycles(): array
    {
        $versions = $this->latestVersions();

        $cycles = $versions
            ->mapWithKeys(fn (PatternVersion $version): array => [
                $version->getKey() => $version->pattern->name.' ('.implode(' ← ', $this->stepNames($version)).')',
            ])
            ->all();

        if ($this->standardVersion($versions) === null) {
            $cycles[self::STANDARD] = implode(' ← ', $this->steps(self::STANDARD));
        }

        return $cycles;
    }

    /** The cycle most groups follow now, or the standard one. */
    public function defaultCycle(): int|string
    {
        $versions = $this->latestVersions();

        $followed = $this->groups()
            ->map(fn (WorkGroup $group): ?int => $this->intended($group, CarbonImmutable::today())?->pattern_version_id)
            ->filter(fn (?int $id): bool => $id !== null && $versions->contains('id', $id))
            ->countBy()
            ->sortDesc()
            ->keys()
            ->first();

        return $followed ?? $this->standardVersion($versions)?->getKey() ?? self::STANDARD;
    }

    /** @return array<int, string> What each place of a cycle does, numbered when two places do the same. */
    public function placeOptions(int|string $cycle): array
    {
        $names = $this->steps($cycle);
        $counts = array_count_values($names);
        $options = [];

        foreach ($names as $index => $name) {
            $title = RosterEntry::offTitle($name);
            $options[$index + 1] = $counts[$name] > 1 ? $title.' ('.($index + 1).')' : $title;
        }

        return $options;
    }

    /**
     * Where each group is on the first day: where its pattern already has it, or else the next free place.
     *
     * @return array<int, int> Place by group id.
     */
    public function places(int|string $cycle, CarbonImmutable $from): array
    {
        $groups = $this->groups();
        $count = max(1, count($this->steps($cycle)));
        $places = [];

        foreach ($groups as $group) {
            $current = $this->currentPlace($group, $cycle, $from, $count);

            if ($current !== null) {
                $places[$group->getKey()] = $current;
            }
        }

        foreach ($groups->values() as $index => $group) {
            $places[$group->getKey()] ??= collect(range(1, $count))->first(fn (int $place): bool => ! in_array($place, $places, true))
                ?? ($index % $count) + 1;
        }

        return $places;
    }

    /**
     * Puts each group on its place from the first day of a period, or from the first one its approved rosters leave
     * open. A group already there is left as it is, with any change scheduled for later. A group that moves loses the
     * changes scheduled for later, up to its next roster, which keeps the arrangement it was made on.
     *
     * @param  array<int, int|string|null>  $chosen  Places by group id; a group left out keeps the one places() gives it.
     * @return list<string> What the user should know about the arrangement.
     */
    public function arrange(int|string $cycle, array $chosen, CarbonImmutable $from, CarbonImmutable $to, ?User $by = null): array
    {
        return DB::transaction(function () use ($cycle, $chosen, $from, $to, $by): array {
            $groups = $this->groups();

            if ($groups->isEmpty()) {
                return [];
            }

            $version = $this->versionOf($cycle);
            $count = $version->steps->count();

            $places = $this->places($version->getKey(), $from);

            foreach ($chosen as $groupId => $place) {
                if (isset($places[$groupId]) && (int) $place >= 1 && (int) $place <= $count) {
                    $places[$groupId] = (int) $place;
                }
            }

            foreach ($groups as $group) {
                $this->move($group, $version, $from->subDays($places[$group->getKey()] - 1), $from, $to, $by);
            }

            $shared = $groups->filter(fn (WorkGroup $group): bool => count(array_keys($places, $places[$group->getKey()], true)) > 1);

            return $groups->count() <= $count && $shared->isNotEmpty()
                ? ['على الترتيب نفسه: '.$shared->pluck('name')->implode('، ').'، فتبقى نوبة بلا موظفين.']
                : [];
        });
    }

    /**
     * Puts the groups that have no pattern at all on the next free places of the cycle the others follow, so a group
     * added after a roster was made can join it. The others stay where they are.
     */
    public function placeNew(CarbonImmutable $from, CarbonImmutable $to, ?User $by = null): void
    {
        DB::transaction(function () use ($from, $to, $by): void {
            $new = $this->groups()->reject(fn (WorkGroup $group): bool => GroupPattern::query()->where('work_group_id', $group->getKey())->exists());

            if ($new->isEmpty()) {
                return;
            }

            $version = $this->versionOf($this->defaultCycle());
            $places = $this->places($version->getKey(), $from);

            foreach ($new as $group) {
                $this->move($group, $version, $from->subDays($places[$group->getKey()] - 1), $from, $to, $by);
            }
        });
    }

    private function versionOf(int|string $cycle): PatternVersion
    {
        return $cycle === self::STANDARD
            ? $this->standardVersion($this->latestVersions()) ?? $this->createStandard()
            : PatternVersion::query()->with('steps.shiftType')->findOrFail($cycle);
    }

    private function move(WorkGroup $group, PatternVersion $version, CarbonImmutable $anchor, CarbonImmutable $from, CarbonImmutable $to, ?User $by): void
    {
        $startsOn = $this->firstOpenDay($group, $from, $to);

        if ($startsOn->gt($to) || $this->follows($this->inForce($group, $startsOn), $version, $anchor)) {
            return;
        }

        $nextRoster = $this->nextRosterStart($group, $to);
        $keptByNext = $nextRoster === null ? null : $this->intended($group, $nextRoster);

        // Changes scheduled for later belonged to the old arrangement, and would undo this one when their day came.
        $later = GroupPattern::query()
            ->where('work_group_id', $group->getKey())
            ->whereDate('starts_on', '>', $startsOn->toDateString())
            ->when($nextRoster !== null, fn ($patterns) => $patterns->whereDate('starts_on', '<', $nextRoster->toDateString()))
            ->get();

        foreach ($later as $scheduled) {
            $this->audit->record(action: 'group.pattern_remove', subject: $group, before: [
                'pattern_version' => $scheduled->pattern_version_id,
                'anchor' => $scheduled->anchor_date->toDateString(),
                'starts_on' => $scheduled->starts_on->toDateString(),
            ]);
            $scheduled->delete();
        }

        $this->assignments->assignGroup($group, $version, $anchor, $startsOn, $by, 'ترتيب المجموعات عند إنشاء الجدول', forBegunPeriod: true);

        // Whoever is added to the next roster later has to follow the arrangement it was made on.
        if ($keptByNext !== null && ! $keptByNext->starts_on->isSameDay($nextRoster)) {
            $this->assignments->assignGroup(
                $group,
                $keptByNext->version,
                CarbonImmutable::instance($keptByNext->anchor_date),
                $nextRoster,
                $by,
                'يبقى الجدول التالي على ترتيبه',
                forBegunPeriod: true,
            );
        }
    }

    private function follows(?GroupPattern $assignment, PatternVersion $version, CarbonImmutable $anchor): bool
    {
        return $assignment !== null
            && $assignment->pattern_version_id === $version->getKey()
            && (int) $anchor->diffInDays(CarbonImmutable::instance($assignment->anchor_date), false) % $version->steps->count() === 0;
    }

    /** The first day of a period after the group's approved rosters in it: those keep the pattern they were made on. */
    private function firstOpenDay(WorkGroup $group, CarbonImmutable $from, CarbonImmutable $to): CarbonImmutable
    {
        $approvedUntil = Roster::query()
            ->where('work_group_id', $group->getKey())
            ->whereDate('period_start', '<=', $to->toDateString())
            ->whereDate('period_end', '>=', $from->toDateString())
            ->whereHas('versions', fn ($versions) => $versions->where('status', RosterVersion::STATUS_APPROVED))
            ->max('period_end');

        return $approvedUntil === null ? $from : CarbonImmutable::parse($approvedUntil)->startOfDay()->addDay()->max($from);
    }

    private function nextRosterStart(WorkGroup $group, CarbonImmutable $after): ?CarbonImmutable
    {
        $start = Roster::query()
            ->where('work_group_id', $group->getKey())
            ->whereDate('period_start', '>', $after->toDateString())
            ->min('period_start');

        return $start === null ? null : CarbonImmutable::parse($start)->startOfDay();
    }

    private function currentPlace(WorkGroup $group, int|string $cycle, CarbonImmutable $from, int $count): ?int
    {
        $assignment = $this->intended($group, $from);

        if ($assignment === null || (string) $assignment->pattern_version_id !== (string) $cycle) {
            return null;
        }

        $offset = (int) CarbonImmutable::instance($assignment->anchor_date)->diffInDays($from, false);

        return (($offset % $count) + $count) % $count + 1;
    }

    private function inForce(WorkGroup $group, CarbonImmutable $day): ?GroupPattern
    {
        return GroupPattern::query()
            ->where('work_group_id', $group->getKey())
            ->whereDate('starts_on', '<=', $day->toDateString())
            ->orderByDesc('starts_on')
            ->first();
    }

    /** The assignment in force on a day, or the first one still to come: what was meant for the group. */
    private function intended(WorkGroup $group, CarbonImmutable $day): ?GroupPattern
    {
        return $this->inForce($group, $day)
            ?? GroupPattern::query()->where('work_group_id', $group->getKey())->orderBy('starts_on')->first();
    }

    /** @return list<string> */
    private function steps(int|string $cycle): array
    {
        if ($cycle !== self::STANDARD) {
            $version = PatternVersion::query()->with('steps.shiftType')->find($cycle);

            return $version === null ? [] : $this->stepNames($version);
        }

        $shifts = ShiftType::query()->whereIn('code', ['day', 'first_night', 'last_night'])->pluck('name', 'code');

        return [$shifts['day'] ?? 'نهار', $shifts['first_night'] ?? 'أول ليل', $shifts['last_night'] ?? 'آخر ليل', 'راحة', 'إجازة'];
    }

    /** @return list<string> */
    private function stepNames(PatternVersion $version): array
    {
        return $version->steps
            ->map(fn (PatternStep $step): string => $step->shiftType->name ?? $step->off_label ?? 'راحة')
            ->values()
            ->all();
    }

    /** @return Collection<int, PatternVersion> The latest version of each active pattern. */
    private function latestVersions(): Collection
    {
        return Pattern::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->with('versions.steps.shiftType', 'versions.pattern')
            ->get()
            ->map(fn (Pattern $pattern): ?PatternVersion => $pattern->versions->sortByDesc('version_no')->first())
            ->filter()
            ->values();
    }

    /** @param  Collection<int, PatternVersion>  $versions */
    private function standardVersion(Collection $versions): ?PatternVersion
    {
        return $versions->first(fn (PatternVersion $version): bool => $version->steps
            ->map(fn (PatternStep $step): string => $step->shiftType->code ?? 'off:'.($step->off_label ?? 'راحة'))
            ->values()
            ->all() === ['day', 'first_night', 'last_night', 'off:راحة', 'off:إجازة']);
    }

    private function createStandard(): PatternVersion
    {
        $shift = fn (string $code): array => ['shift_type_id' => ShiftType::query()->where('code', $code)->firstOrFail()->getKey(), 'off_label' => null];

        $name = self::STANDARD_NAME;

        for ($number = 2; Pattern::query()->where('name', $name)->exists(); $number++) {
            $name = self::STANDARD_NAME.' '.$number;
        }

        $pattern = $this->assignments->savePattern(null, $name, [
            $shift('day'),
            $shift('first_night'),
            $shift('last_night'),
            ['shift_type_id' => null, 'off_label' => 'راحة'],
            ['shift_type_id' => null, 'off_label' => 'إجازة'],
        ]);

        return $pattern->versions()->with('steps.shiftType')->firstOrFail();
    }
}
