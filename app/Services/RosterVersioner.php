<?php

namespace App\Services;

use App\Models\CallSignUsage;
use App\Models\Roster;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes after approval happen on a new draft version. The approved version stays as it was.
 */
class RosterVersioner
{
    private const CHUNK_SIZE = 500;

    /** Starts the state diff() gives a day off under its own name, such as the pattern's «إجازة». */
    private const NAMED_OFF = 'off:named:';

    public function __construct(private AuditLogger $audit) {}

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

        return DB::transaction(function () use ($roster, $latest, $by, $reason): RosterVersion {
            $draft = RosterVersion::query()->create([
                'roster_id' => $roster->getKey(),
                'version_no' => $latest->version_no + 1,
                'status' => RosterVersion::STATUS_DRAFT,
                'reason' => $reason,
                'created_by' => $by->getKey(),
            ]);

            $now = now();

            RosterEntry::query()
                ->where('roster_version_id', $latest->getKey())
                ->orderBy('id')
                ->chunk(self::CHUNK_SIZE, function ($entries) use ($draft, $now): void {
                    RosterEntry::query()->insert($entries->map(fn (RosterEntry $entry): array => [
                        'roster_version_id' => $draft->getKey(),
                        'employee_id' => $entry->employee_id,
                        'work_date' => $entry->work_date->toDateString(),
                        'shift_type_id' => $entry->shift_type_id,
                        'off_label' => $entry->off_label,
                        'status' => $entry->status,
                        'source' => $entry->source,
                        'starts_at' => $entry->starts_at?->toDateTimeString(),
                        'ends_at' => $entry->ends_at?->toDateTimeString(),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all());
                });

            app(CallSigns::class)->plan($draft);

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
     * Removes a draft that ended up the same as the published version it was started from. A draft whose shifts already
     * count as worked is kept.
     */
    public function discardUnchanged(RosterVersion $draft): void
    {
        $published = $draft->roster->versions()
            ->where('status', RosterVersion::STATUS_APPROVED)
            ->orderByDesc('version_no')
            ->first();

        if ($draft->isApproved() || $published === null || $this->diff($published, $draft) !== [] || $draft->entries()->whereHas('usage')->exists()) {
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
     * Deletes a roster that was never approved, with its versions, entries and call-sign usage.
     */
    public function deleteDraft(Roster $roster, User $by): void
    {
        if ($roster->versions()->where('status', RosterVersion::STATUS_APPROVED)->exists()) {
            throw ValidationException::withMessages(['roster' => 'الجدول معتمد في نسخة سابقة، ولا يمكن حذفه.']);
        }

        DB::transaction(function () use ($roster, $by): void {
            $versionIds = $roster->versions()->pluck('id');
            $entryIds = RosterEntry::query()->whereIn('roster_version_id', $versionIds)->pluck('id');

            CallSignUsage::query()->whereIn('roster_entry_id', $entryIds)->delete();
            RosterEntry::query()->whereIn('id', $entryIds)->delete();
            RosterVersion::query()->whereIn('id', $versionIds)->delete();

            $this->audit->record(
                action: 'roster.delete_draft',
                subject: $roster,
                before: [
                    'period_start' => $roster->period_start->toDateString(),
                    'period_end' => $roster->period_end->toDateString(),
                    'by' => $by->getKey(),
                ],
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
}
