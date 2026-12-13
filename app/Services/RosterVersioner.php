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

    public function __construct(private AuditLogger $audit) {}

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
        $describe = fn (RosterEntry $entry): string => $entry->shift_type_id !== null
            ? 'shift:'.$entry->shift_type_id
            : 'off:'.$entry->status;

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
