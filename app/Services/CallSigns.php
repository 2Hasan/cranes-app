<?php

namespace App\Services;

use App\Models\CallSign;
use App\Models\CallSignSequence;
use App\Models\CallSignUsage;
use App\Models\EmployeeCallSignPin;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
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
     * The signs rotate in the order of the group's sequence, or in their listed order when it has none.
     */
    public function plan(RosterVersion $version, bool $onlyMissing = false): void
    {
        if ($version->isApproved()) {
            return;
        }

        $version->loadMissing('roster');
        $groupId = $version->roster->work_group_id;
        $ids = $this->rotation($groupId);

        $entries = RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->working()
            ->orderBy('starts_at')
            ->get();

        if ($entries->isEmpty()) {
            return;
        }

        $worked = $this->workedSigns($groupId, $version);
        $pins = EmployeeCallSignPin::query()->where('enabled', true)->pluck('call_sign_id', 'employee_id');
        $perEmployee = $this->settings->get('call_sign_mode') !== 'group';
        $avoidClashes = (bool) $this->settings->get('call_sign_duplicate_rule');

        $cursor = [];
        $busy = [];

        if ($onlyMissing) {
            foreach ($entries->whereNotNull('call_sign_id') as $entry) {
                $this->occupy($busy, $entry->call_sign_id, [CarbonImmutable::instance($entry->starts_at), CarbonImmutable::instance($entry->ends_at)]);
            }
        }

        foreach ($entries as $entry) {
            $key = $perEmployee ? $entry->employee_id : $groupId;
            $dateKey = $entry->employee_id.'|'.$entry->work_date->toDateString();
            $window = [CarbonImmutable::instance($entry->starts_at), CarbonImmutable::instance($entry->ends_at)];

            if ($onlyMissing && $entry->call_sign_id !== null) {
                $position = array_search($entry->call_sign_id, $ids, true);

                if ($position !== false) {
                    $cursor[$key] = $position;
                }

                continue;
            }

            if (! array_key_exists($key, $cursor)) {
                $cursor[$key] = $this->lastIndex($groupId, $ids, $perEmployee ? $entry->employee_id : null);
            }

            if ($worked->has($dateKey)) {
                $position = array_search($worked[$dateKey], $ids, true);

                if ($position !== false) {
                    $cursor[$key] = $position;
                }

                $this->occupy($busy, $worked[$dateKey], $window);
                $entry->update(['call_sign_id' => $worked[$dateKey]]);

                continue;
            }

            if ($pins->has($entry->employee_id)) {
                $this->occupy($busy, $pins[$entry->employee_id], $window);
                $entry->update(['call_sign_id' => $pins[$entry->employee_id]]);

                continue;
            }

            if ($ids === []) {
                continue;
            }

            // Walks the rotation to the next sign that is free at that time. When every sign clashes
            // (more shifts than signs at once), the rotation's next sign is used and the clash is left visible.
            $tries = count($ids);

            do {
                $cursor[$key] = ($cursor[$key] + 1) % count($ids);
                $candidate = $ids[$cursor[$key]];
                $clash = $avoidClashes && $this->clashes($busy, $candidate, $window);
                $tries--;
            } while ($clash && $tries > 0);

            $this->occupy($busy, $candidate, $window);
            $entry->update(['call_sign_id' => $candidate]);
        }
    }

    /**
     * Gives someone moved onto a shift another sign when the one they have is already used on it, in their roster or
     * another group's. A pinned sign stays theirs, and so does any sign when the duplicate rule is off.
     */
    public function avoidClash(RosterEntry $entry): void
    {
        if (! $entry->isWorking() || $entry->call_sign_id === null || ! $this->settings->get('call_sign_duplicate_rule')
            || EmployeeCallSignPin::query()->where('employee_id', $entry->employee_id)->where('enabled', true)->exists()) {
            return;
        }

        $date = $entry->work_date->toDateString();
        $day = CarbonImmutable::parse($date);

        $taken = RosterEntry::query()
            ->whereIn('roster_version_id', [...$this->selection->newest($day, $day)[$date], $entry->roster_version_id])
            ->whereDate('work_date', $date)
            ->where('shift_type_id', $entry->shift_type_id)
            ->whereKeyNot($entry->getKey())
            ->working()
            ->whereNotNull('call_sign_id')
            ->pluck('call_sign_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if (! in_array((int) $entry->call_sign_id, $taken, true)) {
            return;
        }

        $free = collect($this->rotation($entry->version->roster->work_group_id))
            ->merge(CallSign::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->pluck('id'))
            ->first(fn (int $id): bool => ! in_array($id, $taken, true));

        if ($free !== null) {
            $entry->update(['call_sign_id' => $free]);
        }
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

        return $ids !== []
            ? $ids
            : CallSign::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->pluck('id')->all();
    }

    /**
     * @param  array<int, list<array{0: CarbonImmutable, 1: CarbonImmutable}>>  $busy
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $window
     */
    private function occupy(array &$busy, int $callSignId, array $window): void
    {
        $busy[$callSignId][] = $window;
    }

    /**
     * @param  array<int, list<array{0: CarbonImmutable, 1: CarbonImmutable}>>  $busy
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $window
     */
    private function clashes(array $busy, int $callSignId, array $window): bool
    {
        foreach ($busy[$callSignId] ?? [] as [$start, $end]) {
            if ($start->lt($window[1]) && $end->gt($window[0])) {
                return true;
            }
        }

        return false;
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
    public function setManual(RosterEntry $entry, CallSign $callSign, User $by, string $reason): RosterEntry
    {
        if ($entry->version->isApproved()) {
            throw ValidationException::withMessages(['version' => 'الجدول معتمد. التعديل يتم بنسخة جديدة.']);
        }

        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب تغيير النداء.']);
        }

        if ((bool) $this->settings->get('call_sign_duplicate_rule')) {
            $clash = RosterEntry::query()
                ->where('roster_version_id', $entry->roster_version_id)
                ->where('call_sign_id', $callSign->getKey())
                ->where('id', '!=', $entry->getKey())
                ->working()
                ->where('starts_at', '<', $entry->ends_at)
                ->where('ends_at', '>', $entry->starts_at)
                ->exists();

            if ($clash) {
                throw ValidationException::withMessages(['call_sign' => 'هذا النداء مستخدم في نوبة متزامنة.']);
            }
        }

        return DB::transaction(function () use ($entry, $callSign, $reason): RosterEntry {
            $before = $entry->call_sign_id;
            $entry->update(['call_sign_id' => $callSign->getKey()]);

            $this->audit->record(
                action: 'call_sign.change',
                subject: $entry,
                before: ['call_sign_id' => $before],
                after: ['call_sign_id' => $callSign->getKey()],
                reason: $reason,
            );

            return $entry;
        });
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
