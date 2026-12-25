<?php

namespace App\Services;

use App\Models\CoverAssignment;
use App\Models\Roster;
use App\Models\RosterVersion;
use Illuminate\Support\Collection;

/**
 * One roster as the user sees it: every group's roster for the same period, taken together.
 */
class RosterPeriod
{
    /** No group's roster was approved yet. */
    public const DRAFT = 'draft';

    /** In use, with changes on top of it that wait for approval. */
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const EMPTY = 'none';

    public function __construct(private Roster $roster) {}

    public function status(): string
    {
        $versions = $this->versions();
        $drafts = $versions->reject(fn (RosterVersion $version): bool => $version->isApproved());

        return match (true) {
            $versions->isEmpty() => self::EMPTY,
            $drafts->isEmpty() => self::APPROVED,
            $drafts->count() < $versions->count(), $this->waitingChanges()->isNotEmpty() => self::PENDING,
            default => self::DRAFT,
        };
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::APPROVED => 'معتمد',
            self::PENDING => 'تعديلات لم تُعتمد',
            self::DRAFT => 'مسودة',
            default => 'فارغ',
        };
    }

    /** The colour of the status, as Filament names it. */
    public static function statusColor(string $status): string
    {
        return match ($status) {
            self::APPROVED => 'success',
            self::PENDING => 'warning',
            default => 'gray',
        };
    }

    /**
     * One roster for each group, in the groups' order: the one in use when a period was made twice.
     *
     * @return Collection<int, Roster>
     */
    public function rosters(): Collection
    {
        return $this->roster->samePeriod()
            ->with(['group', 'versions'])
            ->orderBy('id')
            ->get()
            ->groupBy('work_group_id')
            ->map(fn (Collection $own): Roster => $own
                ->filter(fn (Roster $roster): bool => $roster->versions->contains(fn (RosterVersion $version): bool => $version->isApproved()))
                ->last() ?? $own->last())
            ->sortBy(fn (Roster $roster): string => $roster->group->name)
            ->values();
    }

    /** @return Collection<int, RosterVersion> The newest version of each group's roster. */
    public function versions(): Collection
    {
        return $this->rosters()
            ->map(fn (Roster $roster): ?RosterVersion => $roster->versions->sortBy('version_no')->last()?->setRelation('roster', $roster))
            ->filter()
            ->values();
    }

    /** @return Collection<int, RosterVersion> The newest versions that are not approved. */
    public function drafts(): Collection
    {
        return $this->versions()->reject(fn (RosterVersion $version): bool => $version->isApproved())->values();
    }

    /** @return Collection<int, RosterVersion> The drafts that change a roster already approved. */
    public function waitingChanges(): Collection
    {
        return $this->drafts()
            ->filter(fn (RosterVersion $draft): bool => $draft->roster->versions->contains(fn (RosterVersion $version): bool => $version->isApproved()))
            ->values();
    }

    /**
     * The rosters of other periods that some of these days are shown from and that were never approved. Approving this
     * one does not approve them.
     *
     * @return Collection<int, Roster>
     */
    public function draftsOfOtherPeriods(): Collection
    {
        $shown = array_unique(array_merge(...array_values(app(RosterSelection::class)->period($this->roster))));

        return Roster::query()
            ->whereHas('versions', fn ($versions) => $versions->whereKey($shown))
            ->whereDoesntHave('versions', fn ($versions) => $versions->where('status', RosterVersion::STATUS_APPROVED))
            ->whereKeyNot($this->roster->samePeriod()->pluck('id')->all())
            ->with('group')
            ->orderBy('period_start')
            ->get()
            ->sortBy('group.name')
            ->values();
    }

    /** @return Collection<int, Roster> Every roster of the period that was never approved. */
    public function deletable(): Collection
    {
        return $this->roster->samePeriod()
            ->whereDoesntHave('versions', fn ($versions) => $versions->where('status', RosterVersion::STATUS_APPROVED))
            ->get();
    }

    /** Whether any group's roster of the period was approved, even if changes wait on top of it. */
    public function wasApproved(): bool
    {
        return $this->roster->samePeriod()
            ->whereHas('versions', fn ($versions) => $versions->where('status', RosterVersion::STATUS_APPROVED))
            ->exists();
    }

    /** How many approved covers fall on the period. A roster made again does not bring them back. */
    public function approvedCovers(): int
    {
        return CoverAssignment::query()
            ->approved()
            ->whereIn('work_group_id', $this->roster->samePeriod()->select('work_group_id'))
            ->whereDate('work_date', '>=', $this->roster->period_start->toDateString())
            ->whereDate('work_date', '<=', $this->roster->period_end->toDateString())
            ->count();
    }
}
