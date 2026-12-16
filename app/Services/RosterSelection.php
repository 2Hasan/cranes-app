<?php

namespace App\Services;

use App\Models\Roster;
use App\Models\RosterVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Which roster versions are on show on each day when the groups are seen together: one roster per group, at its
 * newest version, drafts included.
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
        $isPublished = fn (Roster $roster): bool => $roster->versions
            ->contains(fn (RosterVersion $version): bool => $version->isApproved());

        $byDate = [];

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $date = $day->toDateString();

            $picked = $rosters
                ->filter(fn (Roster $roster): bool => $roster->period_start->toDateString() <= $date
                    && $roster->period_end->toDateString() >= $date)
                ->groupBy('work_group_id')
                ->flatMap(fn (Collection $own): Collection => $own->contains($isPublished)
                    ? $own->filter($isPublished)
                    : $own->take(-1))
                ->map(fn (Roster $roster): int => $roster->versions->sortBy('version_no')->last()->getKey())
                ->values()
                ->all();

            $byDate[$date] = [...$always, ...$picked];
        }

        return $byDate;
    }
}
