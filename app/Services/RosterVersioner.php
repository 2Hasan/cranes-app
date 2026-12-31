<?php

namespace App\Services;

use App\Models\CallSignUsage;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes after approval happen on a new version. The approved version stays as it was.
 */
class RosterVersioner
{
    private const CHUNK_SIZE = 500;

    /** Starts the state diff() gives a day off under its own name, such as the cycle's «إجازة شفت». */
    private const NAMED_OFF = 'off:named:';

    public function __construct(
        private AuditLogger $audit,
        private CompensatoryDays $compensatory,
    ) {}

    /**
     * The words for the named days off among some changes, to add to the words for the other states.
     *
     * @param  list<array{employee_id: int, date: string, before: ?string, after: ?string}>  $changes
     * @return array<string, string>
     */
    public static function namedOffLabels(array $changes): array
    {
        return collect($changes)
            ->flatMap(fn (array $change): array => [$change['before'], $change['after']])
            ->filter(fn (?string $state): bool => str_starts_with((string) $state, self::NAMED_OFF))
            ->mapWithKeys(fn (string $state): array => [$state => substr($state, strlen(self::NAMED_OFF))])
            ->all();
    }

    /**
     * Starts a new draft from the latest approved version, copying every entry. Returns the draft.
     */
    public function newDraft(Roster $roster, User $by, string $reason): RosterVersion
    {
        $latest = $roster->latestVersion();

        if ($latest === null) {
            throw ValidationException::withMessages(['roster' => 'لا توجد نسخة لهذا الجدول.']);
        }

        if (! $latest->isApproved()) {
            return $latest;
        }

        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب التعديل على الجدول المعتمد.']);
        }

        return DB::transaction(function () use ($latest, $by, $reason): RosterVersion {
            $draft = $this->copy($latest, $latest->version_no + 1, $by, $reason);

            app(CallSigns::class)->plan($draft, onlyMissing: true);

            $this->audit->record(
                action: 'roster.new_version',
                subject: $draft,
                after: ['from_version' => $latest->version_no, 'version' => $draft->version_no],
                reason: $reason,
            );

            return $draft;
        });
    }

    /**
     * Carries a decision that is already made, such as an approved leave, into the schedule in use, so nobody has to
     * approve it a second time. An approved roster gets a new version that is approved at once. A draft waiting on top of
     * it gets the same change and stays the newest version, still a draft. A roster never approved is changed in its draft.
     *
     * @param  callable(RosterVersion): bool  $affects  Whether a version has anything to change.
     * @param  callable(RosterVersion): mixed  $change
     */
    public function amend(Roster $roster, User $by, string $reason, callable $affects, callable $change): void
    {
        DB::transaction(function () use ($roster, $by, $reason, $affects, $change): void {
            Roster::query()->whereKey($roster->getKey())->lockForUpdate()->first();

            $latest = $roster->latestVersion();
            $published = $roster->publishedVersion();

            if ($latest === null) {
                return;
            }

            if (! $latest->isApproved() && $affects($latest)) {
                $this->change($latest, $change);
            }

            if ($published === null || ! $affects($published)) {
                return;
            }

            $number = $latest->version_no + 1;

            if (! $latest->isApproved()) {
                $number = $latest->version_no;
                $latest->update(['version_no' => $number + 1]);
            }

            $version = $this->copy($published, $number, $by, $reason);
            $this->change($version, $change);

            $version->update([
                'status' => RosterVersion::STATUS_APPROVED,
                'approved_by' => $by->getKey(),
                'approved_at' => now(),
            ]);

            $this->compensatory->settle($version, $published, $by);

            $this->audit->record(
                action: 'roster.amend',
                subject: $version,
                after: ['from_version' => $published->version_no, 'version' => $version->version_no],
                reason: $reason,
            );
        });
    }

    /** @param  callable(RosterVersion): mixed  $change */
    private function change(RosterVersion $draft, callable $change): void
    {
        $signs = app(CallSigns::class);
        $before = $signs->shiftsOn($draft);
        $change($draft);
        $signs->planChanged($draft, $before);
    }

    /** A draft with every entry of a version, call signs included. */
    private function copy(RosterVersion $from, int $number, User $by, string $reason): RosterVersion
    {
        $copy = RosterVersion::query()->create([
            'roster_id' => $from->roster_id,
            'version_no' => $number,
            'status' => RosterVersion::STATUS_DRAFT,
            'reason' => $reason,
            'created_by' => $by->getKey(),
        ]);

        $now = now();

        RosterEntry::query()
            ->where('roster_version_id', $from->getKey())
            ->orderBy('id')
            ->chunk(self::CHUNK_SIZE, function ($entries) use ($copy, $now): void {
                RosterEntry::query()->insert($entries->map(fn (RosterEntry $entry): array => [
                    'roster_version_id' => $copy->getKey(),
                    'employee_id' => $entry->employee_id,
                    'work_date' => $entry->work_date->toDateString(),
                    'shift_type_id' => $entry->shift_type_id,
                    'call_sign_id' => $entry->call_sign_id,
                    'off_label' => $entry->off_label,
                    'own_day_off' => $entry->own_day_off,
                    'earns_day_off' => $entry->earns_day_off,
                    'status' => $entry->status,
                    'source' => $entry->source,
                    'starts_at' => $entry->starts_at?->toDateTimeString(),
                    'ends_at' => $entry->ends_at?->toDateTimeString(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });

        return $copy;
    }

    /**
     * The entry to change when this one is picked: itself in a draft, or its copy in the roster's draft, which is
     * started when the roster has none.
     */
    public function draftEntry(RosterEntry $entry, User $by, string $reason): RosterEntry
    {
        $draft = $this->newDraft($entry->version->roster, $by, $reason);

        if ($entry->roster_version_id === $draft->getKey()) {
            return $entry;
        }

        $copy = RosterEntry::query()
            ->where('roster_version_id', $draft->getKey())
            ->where('employee_id', $entry->employee_id)
            ->whereDate('work_date', $entry->work_date->toDateString())
            ->where('shift_type_id', $entry->shift_type_id)
            ->where('status', $entry->status)
            ->first();

        if ($copy === null) {
            throw ValidationException::withMessages(['roster' => 'تغيّر الجدول منذ فتح الصفحة. حدّث الصفحة ثم أعد المحاولة.']);
        }

        return $copy;
    }

    /**
     * Removes a draft that ended up the same as the published version it was started from, call signs included. A draft
     * whose shifts already count as worked is kept.
     */
    public function discardUnchanged(RosterVersion $draft): void
    {
        $published = $draft->roster->versions()
            ->where('status', RosterVersion::STATUS_APPROVED)
            ->orderByDesc('version_no')
            ->first();

        if ($draft->isApproved() || $published === null || $this->diff($published, $draft) !== []
            || $this->changedSigns($published, $draft) > 0 || $draft->entries()->whereHas('usage')->exists()) {
            return;
        }

        DB::transaction(function () use ($draft): void {
            $this->audit->record(
                action: 'roster.discard_draft',
                subject: $draft->roster,
                before: ['version' => $draft->version_no],
            );

            $draft->entries()->delete();
            $draft->delete();
        });
    }

    /**
     * Drops the changes waiting on top of an approved roster, so the approved version is the newest again. A shift
     * already counted as worked from the draft stays counted, on the approved one.
     */
    public function discard(RosterVersion $draft, User $by): void
    {
        $published = $draft->roster->publishedVersion();

        if ($draft->isApproved() || $published === null) {
            throw ValidationException::withMessages(['roster' => 'لا توجد تعديلات معلقة على هذا الجدول.']);
        }

        DB::transaction(function () use ($draft, $published, $by): void {
            $kept = $published->entries()->get(['id', 'employee_id', 'work_date'])
                ->mapWithKeys(fn (RosterEntry $entry): array => [$entry->employee_id.'|'.$entry->work_date->toDateString() => $entry->getKey()]);

            CallSignUsage::query()
                ->whereIn('roster_entry_id', $draft->entries()->select('id'))
                ->get()
                ->each(function (CallSignUsage $usage) use ($kept): void {
                    $entryId = $kept->get($usage->employee_id.'|'.$usage->work_date->toDateString());

                    if ($entryId !== null && CallSignUsage::query()->where('roster_entry_id', $entryId)->doesntExist()) {
                        $usage->update(['roster_entry_id' => $entryId]);
                    }
                });

            $this->audit->record(
                action: 'roster.discard_draft',
                subject: $draft->roster,
                before: ['version' => $draft->version_no, 'by' => $by->getKey()],
            );

            $draft->entries()->delete();
            $draft->delete();
        });
    }

    /**
     * Deletes a roster that was never approved, with its versions, entries and call-sign usage.
     */
    public function deleteDraft(Roster $roster, User $by): void
    {
        if ($roster->versions()->where('status', RosterVersion::STATUS_APPROVED)->exists()) {
            throw ValidationException::withMessages(['roster' => 'الجدول معتمد في نسخة سابقة، ولا يمكن حذفه.']);
        }

        $this->erase($roster, $by, 'roster.delete_draft');
    }

    /**
     * Deletes the roster of a period for every group, approved or not, with all its versions. Leave, covers, points and
     * day notes are kept on their own and stay. A compensatory day earned on the roster stays for a day already worked,
     * and is taken back from today on. Only the system admin may, and only with a reason.
     */
    public function deletePeriod(Roster $roster, User $by, string $reason): void
    {
        if (! $by->hasRole('admin')) {
            throw ValidationException::withMessages(['roster' => 'حذف الجدول المعتمد لمدير النظام فقط.']);
        }

        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب حذف الجدول.']);
        }

        DB::transaction(function () use ($roster, $by, $reason): void {
            foreach ($roster->samePeriod()->lockForUpdate()->get() as $own) {
                $this->erase($own, $by, 'roster.delete_approved', $reason);
            }
        });
    }

    private function erase(Roster $roster, User $by, string $action, ?string $reason = null): void
    {
        DB::transaction(function () use ($roster, $by, $action, $reason): void {
            $published = $roster->publishedVersion();
            $worked = $published === null ? [] : $this->compensatory->workedIn($published, CarbonImmutable::today());
            $entries = RosterEntry::query()->whereIn('roster_version_id', $roster->versions()->select('id'));

            CallSignUsage::query()->whereIn('roster_entry_id', $entries->clone()->select('id'))->delete();
            $entries->delete();
            $roster->versions()->delete();
            $this->compensatory->settleDays($worked, $by);

            $this->audit->record(
                action: $action,
                subject: $roster,
                before: [
                    'group' => $roster->group->name,
                    'period_start' => $roster->period_start->toDateString(),
                    'period_end' => $roster->period_end->toDateString(),
                    'by' => $by->getKey(),
                ],
                reason: $reason,
            );

            $roster->delete();
        });
    }

    /**
     * What changed between two versions, keyed by employee and date.
     *
     * @return list<array{employee_id: int, date: string, before: ?string, after: ?string}>
     */
    public function diff(RosterVersion $older, RosterVersion $newer): array
    {
        // A leave or an absence keeps its planned shift on the entry, so the status decides, not the shift. A day off
        // under another name than rest is a change of its own.
        $describe = fn (RosterEntry $entry): string => match (true) {
            $entry->isWorking() => 'shift:'.$entry->shift_type_id,
            $entry->status === RosterEntry::STATUS_OFF && ($entry->off_label ?? 'راحة') !== 'راحة' => self::NAMED_OFF.$entry->off_label,
            default => 'off:'.$entry->status,
        };

        $before = RosterEntry::query()->where('roster_version_id', $older->getKey())->with('employee')->get()
            ->keyBy(fn (RosterEntry $entry): string => $entry->employee_id.'|'.$entry->work_date->toDateString());

        $after = RosterEntry::query()->where('roster_version_id', $newer->getKey())->get()
            ->keyBy(fn (RosterEntry $entry): string => $entry->employee_id.'|'.$entry->work_date->toDateString());

        $changes = [];

        foreach ($before->keys()->merge($after->keys())->unique() as $key) {
            [$employeeId, $date] = explode('|', $key);
            $old = $before->get($key);
            $new = $after->get($key);

            $oldValue = $old !== null ? $describe($old) : null;
            $newValue = $new !== null ? $describe($new) : null;

            if ($oldValue !== $newValue) {
                $changes[] = [
                    'employee_id' => (int) $employeeId,
                    'date' => $date,
                    'before' => $oldValue,
                    'after' => $newValue,
                ];
            }
        }

        usort($changes, fn (array $a, array $b): int => [$a['date'], $a['employee_id']] <=> [$b['date'], $b['employee_id']]);

        return $changes;
    }

    /** How many shifts that are the same in two versions have another call sign in the newer one. */
    public function changedSigns(RosterVersion $older, RosterVersion $newer): int
    {
        $signs = fn (RosterVersion $version): Collection => $version->entries()->working()
            ->get(['employee_id', 'work_date', 'shift_type_id', 'call_sign_id'])
            ->mapWithKeys(fn (RosterEntry $entry): array => [
                $entry->employee_id.'|'.$entry->work_date->toDateString().'|'.$entry->shift_type_id => (int) $entry->call_sign_id,
            ]);

        $before = $signs($older);

        return $signs($newer)
            ->filter(fn (int $sign, string $shift): bool => $before->has($shift) && $before[$shift] !== $sign)
            ->count();
    }
}
