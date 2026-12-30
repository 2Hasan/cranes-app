<?php

namespace App\Services;

use App\Models\CallSign;
use App\Models\CallSignSequence;
use App\Models\CallSignUsage;
use App\Models\Employee;
use App\Models\EmployeeCallSignPin;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Call-sign rotation. Planned signs go on the draft entries; a sign is only used up (committed) once the
 * shift has been worked. A worked shift is recognised by employee, date and group, so a new draft version
 * (with new entry rows) never counts or plans it again.
 */
class CallSigns
{
    public function __construct(
        private WorkforceSettings $settings,
        private AuditLogger $audit,
        private RosterSelection $selection,
    ) {}

    /**
     * Plans the signs of a draft version. Worked shifts keep the sign they used and the rotation continues
     * after them. Entries that are not working (off, leave) get no sign. With $onlyMissing, entries that
     * already have a sign keep it and only the others get one.
     *
     * With the duplicate rule on, nobody shares a sign with someone at the same time, or with another group on the same
     * shift. Pinned signs are given out first, so the others get what is left. When the signs run out, whoever is left
     * has none.
     *
     * The signs rotate in the order of the group's sequence, or in their listed order when it has none. The fixed ones
     * are given out first on every shift, so the others are only for whoever is left, each time someone else.
     */
    public function plan(RosterVersion $version, bool $onlyMissing = false): void
    {
        if ($version->isApproved()) {
            return;
        }

        $version->loadMissing('roster');
        $groupId = $version->roster->work_group_id;

        $entries = $version->entries()->working()->with('version.roster')->orderBy('starts_at')->orderBy('id')->get();

        if ($entries->isEmpty()) {
            return;
        }

        $worked = $this->workedSigns($groupId, $version);
        $pins = $this->pins();
        $avoidClashes = $this->avoidsClashes();
        $settled = [];
        $busy = [];

        foreach ($avoidClashes ? $this->besides($entries, $groupId) : [] as $other) {
            $busy[$other->call_sign_id][] = $this->slot($other);
        }

        foreach ($entries as $entry) {
            $sign = $onlyMissing && $entry->call_sign_id !== null
                ? $entry->call_sign_id
                : $worked->get($entry->employee_id.'|'.$entry->work_date->toDateString());

            if ($sign !== null) {
                $settled[$entry->getKey()] = $sign;
                $busy[$sign][] = $this->slot($entry);
            }
        }

        $displaced = $this->reservePins($entries, $pins, $settled, $busy, $avoidClashes);

        $fixed = $this->fixedSigns();
        $ids = array_values(array_unique([...$this->rotation($groupId), ...$fixed]));
        $spares = array_diff($this->activeSigns(), $ids);
        $perEmployee = $this->settings->get('call_sign_mode') !== 'group';
        $cursor = [];
        $lastExtra = $this->lastExtraSigns($entries, $fixed);

        foreach ($entries->groupBy($this->shiftKey(...)) as $shift) {
            // Whoever had an extra sign last comes first, so the next one falls to someone else.
            foreach ($shift->sortByDesc(fn (RosterEntry $entry): string => $lastExtra[$entry->employee_id] ?? '') as $entry) {
                $key = $perEmployee ? $entry->employee_id : $groupId;
                $sign = $settled[$entry->getKey()] ?? null;

                if ($sign === null) {
                    $cursor[$key] ??= $this->lastIndex($groupId, $ids, $perEmployee ? $entry->employee_id : null);
                    $slot = $this->slot($entry);
                    $isFree = fn (int $id): bool => ! $avoidClashes || $this->holders($busy, $id, $slot) === [];
                    $position = $this->nextPosition($ids, $cursor[$key], fn (int $id): bool => in_array($id, $fixed, true) && $isFree($id))
                        ?? $this->nextPosition($ids, $cursor[$key], $isFree);

                    if ($position !== null) {
                        $cursor[$key] = $position;
                    }

                    $sign = $position !== null ? $ids[$position] : Arr::first($spares, $isFree);

                    if ($sign !== null) {
                        $busy[$sign][] = $slot;
                    }
                } elseif ($sign !== $pins->get($entry->employee_id) && ($position = array_search($sign, $ids, true)) !== false) {
                    $cursor[$key] = $position;
                }

                if ($fixed !== [] && $sign !== null && ! in_array($sign, $fixed, true)) {
                    $lastExtra[$entry->employee_id] = $entry->work_date->toDateString();
                }

                if ($entry->call_sign_id !== $sign) {
                    $entry->update(['call_sign_id' => $sign]);
                }
            }
        }

        foreach ($displaced as $other) {
            $this->giveFreeSign($other);
        }
    }

    /**
     * Who works which shift on a version, to tell {@see planChanged()} how it was before a change.
     *
     * @return Collection<int, string> «employee|date|shift» of each.
     */
    public function shiftsOn(RosterVersion $version): Collection
    {
        return $version->entries()->working()->toBase()->get(['employee_id', 'work_date', 'shift_type_id'])
            ->map(fn (object $entry): string => $entry->employee_id.'|'.substr((string) $entry->work_date, 0, 10).'|'.$entry->shift_type_id);
    }

    /**
     * Plans the signs of a draft after a change to it. Everyone keeps theirs, except where someone left a shift and took
     * a fixed sign away: whoever has an extra one there gets it.
     *
     * @param  Collection<int, string>  $before  Its {@see shiftsOn()} before the change.
     */
    public function planChanged(RosterVersion $version, Collection $before): void
    {
        $this->plan($version, onlyMissing: true);

        $after = $this->shiftsOn($version);
        $changed = $before->diff($after)->merge($after->diff($before))
            ->map(fn (string $shift): string => substr($shift, strpos($shift, '|') + 1))
            ->unique();

        foreach ($changed as $shift) {
            [$date, $shiftTypeId] = explode('|', $shift);
            $this->fillFixed($version, $date, (int) $shiftTypeId);
        }
    }

    /**
     * Spreads the signs again over several rosters together, the largest group first, so the extra signs go to whoever
     * joins it on a shift. On a roster that was approved before, the shifts that
     * already started keep the signs they were worked under.
     *
     * @param  iterable<RosterVersion>  $versions
     */
    public function replan(iterable $versions): void
    {
        DB::transaction(function () use ($versions): void {
            $drafts = collect($versions)
                ->reject(fn (RosterVersion $version): bool => $version->isApproved())
                ->sortByDesc(fn (RosterVersion $version): int => $version->entries()->distinct()->count('employee_id'));

            // All of them are cleared first, so no group is kept from a sign that another one is about to give up.
            foreach ($drafts as $draft) {
                $draft->entries()
                    ->working()
                    ->when($draft->roster->publishedVersion() !== null, fn ($entries) => $entries->where('starts_at', '>', now()->toDateTimeString()))
                    ->update(['call_sign_id' => null]);
            }

            foreach ($drafts as $draft) {
                $this->plan($draft, onlyMissing: true);
                $this->audit->record(action: 'call_sign.replan', subject: $draft);
            }
        });
    }

    /**
     * Ends a repeated sign on the shift someone was moved onto, in their roster or another group's. The one moved gets
     * another sign, unless it is pinned to them or $keeps is set: then whoever else has it does.
     */
    public function avoidClash(RosterEntry $entry, bool $keeps = false): void
    {
        if (! $entry->isWorking() || $entry->call_sign_id === null || ! $this->avoidsClashes()) {
            return;
        }

        $sign = (int) $entry->call_sign_id;
        $pins = $this->pins();
        $holders = $this->sameShift($entry)->filter(fn (RosterEntry $other): bool => (int) $other->call_sign_id === $sign);

        if ($holders->isEmpty()) {
            return;
        }

        if (($keeps || $pins->get($entry->employee_id) === $sign)
            && $holders->every(fn (RosterEntry $holder): bool => $this->givesWay($holder, $sign, $pins))) {
            $holders->each($this->giveFreeSign(...));

            return;
        }

        $this->giveFreeSign($entry);
    }

    /**
     * Pins a sign to someone, or keeps it for them unused when $enabled is false. Two people of one group work the same
     * shifts, so they cannot both have it.
     */
    public function pin(Employee $employee, CallSign $callSign, bool $enabled = true): EmployeeCallSignPin
    {
        $group = $enabled && $this->avoidsClashes() ? $employee->groupOn(CarbonImmutable::today()) : null;

        $owner = $group === null ? null : Employee::query()
            ->whereKeyNot($employee->getKey())
            ->whereIn('id', EmployeeCallSignPin::query()->where('enabled', true)->where('call_sign_id', $callSign->getKey())->select('employee_id'))
            ->get()
            ->first(fn (Employee $other): bool => $other->groupOn(CarbonImmutable::today())?->is($group) ?? false);

        if ($owner !== null) {
            throw ValidationException::withMessages(['call_sign_id' => sprintf(
                'النداء %s مثبّت لـ%s في المجموعة نفسها. اختر نداءً آخر، أو أوقف تثبيته أولاً.',
                SheetLayout::callSignLabel($callSign->code),
                $owner->full_name,
            )]);
        }

        return EmployeeCallSignPin::query()->updateOrCreate(
            ['employee_id' => $employee->getKey()],
            ['call_sign_id' => $callSign->getKey(), 'enabled' => $enabled],
        );
    }

    /**
     * Who is on a shift to come without a sign on some versions, while others on them have one. Empty when no signs are
     * in use.
     *
     * @param  Collection<int, RosterVersion>  $versions
     * @return list<string> Their names.
     */
    public function withoutSign(Collection $versions): array
    {
        $entries = RosterEntry::query()
            ->whereIn('roster_version_id', $versions->map(fn (RosterVersion $version): int => $version->getKey()))
            ->working()
            ->where('ends_at', '>', now()->toDateTimeString());

        if ($entries->clone()->whereNotNull('call_sign_id')->doesntExist()) {
            return [];
        }

        return Employee::withTrashed()
            ->whereIn('id', $entries->whereNull('call_sign_id')->select('employee_id'))
            ->orderBy('full_name')
            ->pluck('full_name')
            ->all();
    }

    /**
     * Settles the pinned signs of the entries that have none settled yet, in the order they were pinned. Whoever else
     * has one of them on a shift gives it up when they can; when they cannot, the pinned one gets another like the rest.
     *
     * @param  Collection<int, RosterEntry>  $entries
     * @param  Collection<int, int>  $pins
     * @param  array<int, int>  $settled  Sign by entry id.
     * @param  array<int, array<int, array{entry: RosterEntry, start: int, end: int, shift: string}>>  $busy  Slots by sign.
     * @return list<RosterEntry> Entries of other groups that gave up their sign and need another.
     */
    private function reservePins(Collection $entries, Collection $pins, array &$settled, array &$busy, bool $avoidClashes): array
    {
        $displaced = [];
        $byEmployee = $entries->groupBy('employee_id');

        foreach ($pins as $employeeId => $sign) {
            foreach ($byEmployee->get($employeeId, []) as $entry) {
                if (isset($settled[$entry->getKey()])) {
                    continue;
                }

                $slot = $this->slot($entry);
                $holders = array_column($avoidClashes ? $this->holders($busy, $sign, $slot) : [], 'entry');

                if (! collect($holders)->every(fn (RosterEntry $holder): bool => $this->givesWay($holder, $sign, $pins))) {
                    continue;
                }

                foreach ($holders as $holder) {
                    unset($settled[$holder->getKey()]);

                    if ($holder->roster_version_id !== $entry->roster_version_id) {
                        $displaced[] = $holder;
                    }
                }

                $settled[$entry->getKey()] = $sign;
                $busy[$sign] = [
                    ...array_filter($busy[$sign] ?? [], fn (array $taken): bool => ! in_array($taken['entry'], $holders, true)),
                    $slot,
                ];
            }
        }

        return $displaced;
    }

    /**
     * An entry with its times as plain numbers, because every sign is compared with many of them.
     *
     * @return array{entry: RosterEntry, start: int, end: int, shift: string}
     */
    private function slot(RosterEntry $entry): array
    {
        return [
            'entry' => $entry,
            'start' => $entry->starts_at->getTimestamp(),
            'end' => $entry->ends_at->getTimestamp(),
            'shift' => $this->shiftKey($entry),
        ];
    }

    /**
     * Whoever has a sign while an entry is on shift: at any overlapping time in its own roster, and on the same shift in
     * another group's.
     *
     * @param  array<int, array<int, array{entry: RosterEntry, start: int, end: int, shift: string}>>  $busy  Slots by sign.
     * @param  array{entry: RosterEntry, start: int, end: int, shift: string}  $slot
     * @return array<int, array{entry: RosterEntry, start: int, end: int, shift: string}>
     */
    private function holders(array $busy, int $sign, array $slot): array
    {
        return array_filter($busy[$sign] ?? [], fn (array $taken): bool => $taken['shift'] === $slot['shift']
            || ($taken['start'] < $slot['end'] && $taken['end'] > $slot['start']
                && $taken['entry']->roster_version_id === $slot['entry']->roster_version_id));
    }

    /**
     * Whether someone can be given another sign than the one they have: not on an approved roster, not after working the
     * shift with it, and not when it is pinned to them.
     *
     * @param  Collection<int, int>  $pins
     */
    private function givesWay(RosterEntry $holder, int $sign, Collection $pins): bool
    {
        return ! $holder->version->isApproved()
            && $pins->get($holder->employee_id) !== $sign
            && CallSignUsage::query()
                ->where('employee_id', $holder->employee_id)
                ->where('work_group_id', $holder->version->roster->work_group_id)
                ->whereDate('work_date', $holder->work_date->toDateString())
                ->doesntExist();
    }

    /** Gives an entry the first sign that nobody on its shift has, or none when they are all taken. */
    private function giveFreeSign(RosterEntry $entry): void
    {
        $taken = $this->sameShift($entry)->map(fn (RosterEntry $other): int => (int) $other->call_sign_id)->all();
        $signs = [...$this->fixedSigns(), ...$this->rotation($entry->version->roster->work_group_id), ...$this->activeSigns()];

        $entry->update(['call_sign_id' => Arr::first($signs, fn (int $id): bool => ! in_array($id, $taken, true))]);
    }

    /** Gives the fixed signs that nobody has on a shift to come to those on it with an extra one, when they can change. */
    private function fillFixed(RosterVersion $version, string $date, int $shiftTypeId): void
    {
        $fixed = $this->fixedSigns();

        if ($fixed === [] || ! $this->avoidsClashes()) {
            return;
        }

        $onShift = $this->onShift($version, $date, $shiftTypeId);
        $free = array_values(array_diff($fixed, $onShift->pluck('call_sign_id')->all()));
        $pins = $this->pins();

        $onShift
            ->filter(fn (RosterEntry $entry): bool => ! in_array((int) $entry->call_sign_id, $fixed, true)
                && $entry->starts_at->isFuture()
                && $this->givesWay($entry, (int) $entry->call_sign_id, $pins))
            ->take(count($free))
            ->values()
            ->each(fn (RosterEntry $entry, int $index) => $entry->update(['call_sign_id' => $free[$index]]));
    }

    /** @return Collection<int, RosterEntry> Everyone else on an entry's shift who has a sign, as {@see onShift()} finds them. */
    private function sameShift(RosterEntry $entry): Collection
    {
        return $this->onShift($entry->version, $entry->work_date->toDateString(), (int) $entry->shift_type_id)
            ->reject(fn (RosterEntry $other): bool => $other->is($entry));
    }

    /**
     * Everyone on a shift who has a sign, in a version and in the other groups' rosters. Another version of the same
     * roster has the same people again, so it is left out.
     *
     * @return Collection<int, RosterEntry>
     */
    private function onShift(RosterVersion $version, string $date, int $shiftTypeId): Collection
    {
        $day = CarbonImmutable::parse($date);
        $groupId = $version->roster->work_group_id;

        return RosterEntry::query()
            ->where(fn ($entries) => $entries
                ->where('roster_version_id', $version->getKey())
                ->orWhere(fn ($others) => $others
                    ->whereIn('roster_version_id', $this->selection->newest($day, $day)[$date])
                    ->whereHas('version.roster', fn ($roster) => $roster->where('work_group_id', '!=', $groupId))))
            ->whereDate('work_date', $date)
            ->where('shift_type_id', $shiftTypeId)
            ->working()
            ->whereNotNull('call_sign_id')
            ->with('version.roster')
            ->get();
    }

    /**
     * Those of the other groups who have a sign on the same shifts on the same days as some entries.
     *
     * @param  Collection<int, RosterEntry>  $entries
     * @return Collection<int, RosterEntry>
     */
    private function besides(Collection $entries, int $groupId): Collection
    {
        $shifts = $entries->map($this->shiftKey(...))->flip();
        $dates = $entries->map(fn (RosterEntry $entry): string => $entry->work_date->toDateString());
        $versions = $this->selection->newest(CarbonImmutable::parse($dates->min()), CarbonImmutable::parse($dates->max()));

        return RosterEntry::query()
            ->whereIn('roster_version_id', array_unique(array_merge(...array_values($versions))))
            ->whereHas('version.roster', fn ($roster) => $roster->where('work_group_id', '!=', $groupId))
            ->working()
            ->whereNotNull('call_sign_id')
            ->with('version.roster')
            ->get()
            ->filter(fn (RosterEntry $entry): bool => $shifts->has($this->shiftKey($entry))
                && in_array($entry->roster_version_id, $versions[$entry->work_date->toDateString()], true));
    }

    private function shiftKey(RosterEntry $entry): string
    {
        return $entry->work_date->toDateString().'|'.$entry->shift_type_id;
    }

    /** @return Collection<int, int> The signs in force for one person each, by employee id, in the order they were pinned. */
    private function pins(): Collection
    {
        return EmployeeCallSignPin::query()
            ->where('enabled', true)
            ->orderBy('id')
            ->pluck('call_sign_id', 'employee_id')
            ->map(fn (mixed $id): int => (int) $id);
    }

    private function avoidsClashes(): bool
    {
        return (bool) $this->settings->get('call_sign_duplicate_rule');
    }

    /**
     * The next position in the rotation whose sign is free, or null when none is.
     *
     * @param  list<int>  $ids
     * @param  callable(int): bool  $isFree
     */
    private function nextPosition(array $ids, int $after, callable $isFree): ?int
    {
        $total = count($ids);

        for ($step = 1; $step <= $total; $step++) {
            $position = ($after + $step) % $total;

            if ($isFree($ids[$position])) {
                return $position;
            }
        }

        return null;
    }

    /**
     * The sign ids in the order they rotate for a group.
     *
     * @return list<int>
     */
    private function rotation(int $groupId): array
    {
        $sequence = CallSignSequence::query()->where('work_group_id', $groupId)->with('items')->first();
        $ids = $sequence?->items->pluck('call_sign_id')->values()->all() ?? [];

        return $ids !== [] ? $ids : $this->activeSigns();
    }

    /** @return list<int> The signs in use that are on every shift, in the listed order. */
    private function fixedSigns(): array
    {
        return CallSign::query()->where('is_active', true)->where('is_fixed', true)->orderBy('sort_order')->orderBy('id')->pluck('id')->all();
    }

    /**
     * The last day each of the people on some entries worked under a sign that is not fixed. Nobody when none are fixed.
     *
     * @param  Collection<int, RosterEntry>  $entries
     * @param  list<int>  $fixed
     * @return array<int, string> Date by employee id.
     */
    private function lastExtraSigns(Collection $entries, array $fixed): array
    {
        return $fixed === [] ? [] : CallSignUsage::query()
            ->whereIn('employee_id', $entries->pluck('employee_id')->unique())
            ->whereNotIn('call_sign_id', $fixed)
            ->groupBy('employee_id')
            ->selectRaw('employee_id, max(work_date) as last_day')
            ->toBase()
            ->pluck('last_day', 'employee_id')
            ->map(fn (string $day): string => substr($day, 0, 10))
            ->all();
    }

    /** @return list<int> Every sign in use, in the listed order. */
    private function activeSigns(): array
    {
        return CallSign::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->pluck('id')->all();
    }

    /**
     * Commits every worked shift that has a planned sign and has ended. Only the version in use counts, because a
     * shift on an older one may have become a leave since. A shift is counted once per employee, date and group.
     */
    public function commitWorked(CarbonImmutable $now): int
    {
        $due = RosterEntry::query()
            ->whereIn('roster_version_id', RosterVersion::currentIds())
            ->working()
            ->whereNotNull('call_sign_id')
            ->where('ends_at', '<=', $now->toDateTimeString())
            ->with('version.roster')
            ->get();

        $counted = 0;

        foreach ($due as $entry) {
            $groupId = $entry->version->roster->work_group_id;

            $exists = CallSignUsage::query()
                ->where('employee_id', $entry->employee_id)
                ->where('work_group_id', $groupId)
                ->whereDate('work_date', $entry->work_date->toDateString())
                ->exists();

            if ($exists) {
                continue;
            }

            try {
                CallSignUsage::query()->create([
                    'roster_entry_id' => $entry->getKey(),
                    'employee_id' => $entry->employee_id,
                    'call_sign_id' => $entry->call_sign_id,
                    'work_group_id' => $groupId,
                    'work_date' => $entry->work_date->toDateString(),
                    'committed_at' => $now,
                ]);
            } catch (QueryException) {
                // Another run committed this shift first. The unique index keeps it counted once.
                continue;
            }

            $counted++;
        }

        return $counted;
    }

    /**
     * A supervisor's manual change on a draft. Logged. Refused when the duplicate rule is on and another
     * shift that overlaps in time already has the same sign.
     */
    public function setManual(RosterEntry $entry, CallSign $callSign, User $by, ?string $reason = null): RosterEntry
    {
        $this->refuseApproved($entry);

        $holder = $this->holderOf($callSign->getKey(), $entry);

        if ($holder !== null) {
            throw ValidationException::withMessages(['call_sign' => sprintf(
                'النداء %s مع %s في الوقت نفسه. لتبديله بينهما استخدم «تبديل النداء».',
                SheetLayout::callSignLabel($callSign->code),
                $holder->employee->full_name,
            )]);
        }

        return DB::transaction(function () use ($entry, $callSign, $reason): RosterEntry {
            $before = $entry->call_sign_id;
            $entry->update(['call_sign_id' => $callSign->getKey()]);
            $this->recordChange($entry, 'call_sign.change', $before, $reason);

            return $entry;
        });
    }

    /**
     * Gives each of two people on shift the other one's sign, on drafts. Someone with no sign takes the other's and
     * leaves them with none. Logged for each. Refused when it would repeat a sign on one of their shifts.
     */
    public function swap(RosterEntry $first, RosterEntry $second): void
    {
        $this->refuseApproved($first);
        $this->refuseApproved($second);

        if (! $first->isWorking() || ! $second->isWorking()) {
            throw ValidationException::withMessages(['call_sign' => 'اختر موظفين على نوبة، فمن هو خارج النوبات ليس له نداء.']);
        }

        if ($first->call_sign_id === $second->call_sign_id) {
            throw ValidationException::withMessages(['call_sign' => 'نداء الاثنين واحد، فلا يوجد ما يُبدَّل.']);
        }

        DB::transaction(function () use ($first, $second): void {
            $signs = [$first->call_sign_id, $second->call_sign_id];
            $first->update(['call_sign_id' => $signs[1]]);
            $second->update(['call_sign_id' => $signs[0]]);

            foreach ([$first, $second] as $index => $entry) {
                $holder = $entry->call_sign_id === null ? null : $this->holderOf((int) $entry->call_sign_id, $entry);

                if ($holder !== null) {
                    throw ValidationException::withMessages(['call_sign' => sprintf(
                        'النداء الذي يأخذه %s مع %s في الوقت نفسه.',
                        $entry->employee->full_name,
                        $holder->employee->full_name,
                    )]);
                }

                $this->recordChange($entry, 'call_sign.swap', $signs[$index]);
            }
        });
    }

    private function refuseApproved(RosterEntry $entry): void
    {
        if ($entry->version->isApproved()) {
            throw ValidationException::withMessages(['version' => 'الجدول معتمد. التعديل يتم بنسخة جديدة.']);
        }
    }

    /**
     * Whoever else has a sign while an entry is on shift: at an overlapping time in its roster, or on the same shift in
     * another group's. Nobody when signs may repeat.
     */
    private function holderOf(int $sign, RosterEntry $entry): ?RosterEntry
    {
        if (! $this->avoidsClashes()) {
            return null;
        }

        return $entry->version->entries()
            ->where('call_sign_id', $sign)
            ->whereKeyNot($entry->getKey())
            ->working()
            ->where('starts_at', '<', $entry->ends_at)
            ->where('ends_at', '>', $entry->starts_at)
            ->first() ?? $this->sameShift($entry)->firstWhere('call_sign_id', $sign);
    }

    private function recordChange(RosterEntry $entry, string $action, ?int $before, ?string $reason = null): void
    {
        $this->audit->record(
            action: $action,
            subject: $entry,
            before: ['call_sign_id' => $before],
            after: ['call_sign_id' => $entry->call_sign_id],
            reason: $reason,
        );
    }

    /**
     * The sign history of an employee: every committed usage, newest work date first.
     *
     * @return Collection<int, CallSignUsage>
     */
    public function history(int $employeeId): Collection
    {
        return CallSignUsage::query()
            ->where('employee_id', $employeeId)
            ->with('callSign')
            ->orderByDesc('work_date')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Committed signs for the version's period, keyed by "employee|date".
     *
     * @return Collection<string, int>
     */
    private function workedSigns(int $groupId, RosterVersion $version): Collection
    {
        return CallSignUsage::query()
            ->where('work_group_id', $groupId)
            ->whereBetween('work_date', [
                $version->roster->period_start->toDateString(),
                $version->roster->period_end->toDateString(),
            ])
            ->get()
            ->mapWithKeys(fn (CallSignUsage $usage): array => [
                $usage->employee_id.'|'.$usage->work_date->toDateString() => $usage->call_sign_id,
            ]);
    }

    /**
     * Index in the sequence of the last committed sign (of the employee, or of the group), or -1 when none.
     *
     * @param  list<int>  $ids
     */
    private function lastIndex(int $groupId, array $ids, ?int $employeeId = null): int
    {
        $last = CallSignUsage::query()
            ->where('work_group_id', $groupId)
            ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId))
            ->orderByDesc('committed_at')
            ->orderByDesc('id')
            ->first();

        if ($last === null) {
            return -1;
        }

        $position = array_search($last->call_sign_id, $ids, true);

        return $position === false ? -1 : $position;
    }
}
