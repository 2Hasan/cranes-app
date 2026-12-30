<?php

namespace App\Services;

use App\Models\EmployeePatternOverride;
use App\Models\GroupPattern;
use App\Models\PatternVersion;
use App\Models\RosterEntry;
use App\Models\RosterVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approves a draft version. Blocks refuse approval. Warnings (consecutive days, understaffed shifts)
 * need a written reason. Approval freezes the pattern versions the roster was built from.
 */
class RosterApprover
{
    public function __construct(
        private RosterChecker $checker,
        private RosterVersioner $versioner,
        private CompensatoryDays $compensatory,
        private AuditLogger $audit,
    ) {}

    /**
     * Approves several versions together, or none. All of them are checked before the first is approved, so nobody is
     * notified of a schedule that is then refused.
     *
     * @param  iterable<RosterVersion>  $versions
     * @param  list<int>  $uncompensated  The entries that add no compensatory day although a day off was worked.
     */
    public function approveAll(iterable $versions, User $by, ?string $reason = null, array $uncompensated = []): void
    {
        foreach ($versions as $version) {
            $this->warningsOf($version, $reason);
        }

        DB::transaction(function () use ($versions, $by, $reason, $uncompensated): void {
            $this->compensatory->leaveOut($this->compensatory->dueIn($versions)->whereIn('id', $uncompensated), $reason);

            foreach ($versions as $version) {
                $this->approve($version, $by, $reason);
            }
        });
    }

    /**
     * The warnings of a version that can be approved with this reason; refuses one that cannot.
     *
     * @return list<array<string, mixed>>
     */
    private function warningsOf(RosterVersion $version, ?string $reason): array
    {
        if ($version->isApproved()) {
            throw ValidationException::withMessages(['version' => 'هذه النسخة معتمدة بالفعل.']);
        }

        $checked = $this->checker->check($version);

        $blocks = $this->checker->describe($version, $checked)['blocks'];

        if ($blocks !== []) {
            throw ValidationException::withMessages(['rest' => $blocks]);
        }

        $warnings = [...$checked['findings'], ...$checked['understaffed']];

        if ($warnings !== [] && blank($reason)) {
            throw ValidationException::withMessages([
                'reason' => 'في الجدول '.count($warnings).' تحذيراً. اكتب سبب الاعتماد مع التحذيرات.',
            ]);
        }

        return $warnings;
    }

    public function approve(RosterVersion $version, User $by, ?string $reason = null): RosterVersion
    {
        $warnings = $this->warningsOf($version, $reason);
        $affected = $this->affectedBy($version);
        $replaced = $version->roster->publishedVersion();
        $reason = filled($reason) ? $reason : $version->reason;

        return DB::transaction(function () use ($version, $by, $reason, $warnings, $affected, $replaced): RosterVersion {
            $version->update([
                'status' => RosterVersion::STATUS_APPROVED,
                'approved_by' => $by->getKey(),
                'approved_at' => now(),
                'reason' => $reason,
            ]);

            $this->lockPatterns($version);
            $this->compensatory->settle($version, $replaced, $by);

            app(WorkforceNotifier::class)->rosterApproved($version, $affected);
            app(WorkforceNotifier::class)->understaffed(
                $version->roster,
                array_values(array_filter($warnings, fn (array $warning): bool => isset($warning['shift']))),
            );

            $this->audit->record(
                action: 'roster.approve',
                subject: $version,
                after: ['version' => $version->version_no, 'warnings' => $warnings],
                reason: $reason,
            );

            return $version;
        });
    }

    /**
     * Who the approval concerns: everyone on a first version, and after that only those whose shifts changed.
     *
     * @return list<int>
     */
    private function affectedBy(RosterVersion $version): array
    {
        $published = $version->roster->publishedVersion();

        $employeeIds = $published === null
            ? $version->entries()->distinct()->pluck('employee_id')
            : collect($this->versioner->diff($published, $version))->pluck('employee_id')->unique();

        return $employeeIds->values()->all();
    }

    /** Pattern versions used by an approved roster can no longer be edited in place. */
    private function lockPatterns(RosterVersion $version): void
    {
        $groupId = $version->roster->work_group_id;

        $employeeIds = RosterEntry::query()
            ->where('roster_version_id', $version->getKey())
            ->distinct()
            ->pluck('employee_id');

        $versionIds = GroupPattern::query()
            ->where('work_group_id', $groupId)
            ->pluck('pattern_version_id')
            ->merge(EmployeePatternOverride::query()->whereIn('employee_id', $employeeIds)->pluck('pattern_version_id'))
            ->unique()
            ->all();

        PatternVersion::query()->whereIn('id', $versionIds)->update(['locked' => true]);
    }
}
