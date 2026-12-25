<?php

namespace App\Services;

use App\Models\Roster;
use App\Models\RosterVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Which roster versions are on show on each day when the groups are seen together: one roster per group.
 */
class RosterSelection
{
    /**
     * A group with a published roster for a day is shown from it, and its other drafts for that day are left out;
     * a group with none is shown from its newest draft.
     *
     * @return array<string, list<int>> Version ids by date.
     */
    public function newest(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->byDate($from, $to, $this->rosters($from, $to));
    }

    /**
     * The published schedule alone: each group's approved roster, at its newest approved version.
     *
     * @return array<string, list<int>> Version ids by date.
     */
    public function published(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $published = $this->rosters($from, $to)
            ->filter($this->isPublished(...))
            ->each(fn (Roster $roster) => $roster->setRelation('versions', $roster->versions
                ->filter(fn (RosterVersion $version): bool => $version->isApproved())));

        return $this->byDate($from, $to, $published);
    }

    /** The roster that counts for a group on a day: the published one, or else the newest draft. */
    public function rosterFor(int $groupId, CarbonImmutable $day): ?Roster
    {
        $own = $this->rosters($day, $day)->where('work_group_id', $groupId);

        return $own->filter($this->isPublished(...))->last() ?? $own->last();
    }

    /**
     * The same for the roster page, where the viewed roster stands for its own group.
     *
     * @return array<string, list<int>> Version ids by date.
     */
    public function alongside(Roster $viewed, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $others = $this->rosters($from, $to)
            ->reject(fn (Roster $roster): bool => (int) $roster->work_group_id === (int) $viewed->work_group_id);
        $own = $viewed->latestVersion();

        return $this->byDate($from, $to, $others, $own === null ? [] : [$own->getKey()]);
    }

    /**
     * The same for every day of the viewed roster's period.
     *
     * @return array<string, list<int>> Version ids by date.
     */
    public function period(Roster $viewed): array
    {
        return $this->alongside($viewed, CarbonImmutable::instance($viewed->period_start), CarbonImmutable::instance($viewed->period_end));
    }

    /** @return Collection<int, Roster> */
    private function rosters(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return Roster::query()
            ->whereDate('period_start', '<=', $to->toDateString())
            ->whereDate('period_end', '>=', $from->toDateString())
            ->whereHas('versions')
            ->with('versions')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, Roster>  $rosters
     * @param  list<int>  $always  Versions on show on every day.
     * @return array<string, list<int>>
     */
    private function byDate(CarbonImmutable $from, CarbonImmutable $to, Collection $rosters, array $always = []): array
    {
        $byDate = [];

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $date = $day->toDateString();

            $picked = $rosters
                ->filter(fn (Roster $roster): bool => $roster->period_start->toDateString() <= $date
                    && $roster->period_end->toDateString() >= $date)
                ->groupBy('work_group_id')
                ->map(fn (Collection $own): Roster => $own->filter($this->isPublished(...))->last() ?? $own->last())
                ->map(fn (Roster $roster): int => $roster->versions->sortBy('version_no')->last()->getKey())
                ->values()
                ->all();

            $byDate[$date] = [...$always, ...$picked];
        }

        return $byDate;
    }

    private function isPublished(Roster $roster): bool
    {
        return $roster->versions->contains(fn (RosterVersion $version): bool => $version->isApproved());
    }
}
