<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\PointClaim;
use App\Models\PointsLedgerEntry;
use App\Models\RewardRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Figures for the points dashboard. Points are kept apart: earned (approved earnings), used (approved
 * redemptions), and rewards (claims by status). Only approved points count toward a balance.
 */
class PointsDashboard
{
    private const TOP_LIMIT = 10;

    private const NEAR_LIMIT = 20;

    private const PENDING_LIST_LIMIT = 50;

    public function __construct(private WorkforceSettings $settings) {}

    /**
     * @return array{
     *     summary: array<string, int>,
     *     top: list<array{name: string, points: int}>,
     *     groups: list<array{name: string, points: int}>,
     *     near: list<array{name: string, balance: int, rule: string, missing: int}>,
     *     pendingClaims: list<array{name: string, rule: string, status: string}>
     * }
     */
    public function build(CarbonImmutable $today): array
    {
        $balances = PointsLedgerEntry::query()
            ->where('status', PointsLedgerEntry::STATUS_APPROVED)
            ->selectRaw('employee_id, SUM(points) as total')
            ->groupBy('employee_id')
            ->pluck('total', 'employee_id')
            ->map(fn (mixed $total): int => (int) $total);

        $names = Employee::query()->whereIn('id', $balances->keys())->pluck('full_name', 'id');

        return [
            'summary' => $this->summary($today, $balances),
            'top' => $balances
                ->sortDesc()
                ->take(self::TOP_LIMIT)
                ->map(fn (int $points, int $employeeId): array => ['name' => $names[$employeeId] ?? '—', 'points' => $points])
                ->values()
                ->all(),
            'groups' => $this->groupTotals($today, $balances),
            'near' => $this->nearRewards($today, $balances, $names),
            'pendingClaims' => $this->pendingClaims(),
        ];
    }

    /**
     * @param  Collection<int, int>  $balances
     * @return array<string, int>
     */
    private function summary(CarbonImmutable $today, Collection $balances): array
    {
        return [
            'balance' => (int) $balances->sum(),
            'earnedThisMonth' => (int) PointsLedgerEntry::query()
                ->where('kind', PointsLedgerEntry::KIND_EARN)
                ->where('status', PointsLedgerEntry::STATUS_APPROVED)
                ->whereBetween('operation_date', [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()])
                ->sum('points'),
            'usedTotal' => (int) abs(PointsLedgerEntry::query()
                ->where('kind', PointsLedgerEntry::KIND_REDEEM)
                ->where('status', PointsLedgerEntry::STATUS_APPROVED)
                ->sum('points')),
            'earningsWaiting' => PointsLedgerEntry::query()
                ->where('kind', PointsLedgerEntry::KIND_EARN)
                ->where('status', PointsLedgerEntry::STATUS_PENDING)
                ->count(),
            'rewardsWaiting' => PointClaim::query()
                ->whereIn('status', [PointClaim::STATUS_ELIGIBLE, PointClaim::STATUS_REQUESTED])
                ->count(),
            'rewardsApproved' => PointClaim::query()->where('status', PointClaim::STATUS_APPROVED)->count(),
        ];
    }

    /**
     * Points of each group: the approved balance of every employee who is in the group today.
     *
     * @param  Collection<int, int>  $balances
     * @return list<array{name: string, points: int}>
     */
    private function groupTotals(CarbonImmutable $today, Collection $balances): array
    {
        $date = $today->toDateString();

        $assignments = DB::table('employee_group_assignments as a')
            ->join('work_groups as g', 'g.id', '=', 'a.work_group_id')
            ->whereDate('a.starts_on', '<=', $date)
            ->where(fn ($open) => $open->whereNull('a.ends_on')->orWhereDate('a.ends_on', '>=', $date))
            ->get(['a.employee_id', 'g.name']);

        $totals = [];

        foreach ($assignments as $assignment) {
            $totals[$assignment->name] = ($totals[$assignment->name] ?? 0) + (int) ($balances[$assignment->employee_id] ?? 0);
        }

        ksort($totals);

        return collect($totals)
            ->map(fn (int $points, string $name): array => ['name' => $name, 'points' => $points])
            ->values()
            ->all();
    }

    /**
     * Employees close to a reward they have not reached yet: at least the threshold share of the points needed.
     *
     * @param  Collection<int, int>  $balances
     * @param  Collection<int, string>  $names
     * @return list<array{name: string, balance: int, rule: string, missing: int}>
     */
    private function nearRewards(CarbonImmutable $today, Collection $balances, Collection $names): array
    {
        $rules = RewardRule::query()
            ->where('is_active', true)
            ->inForce($today)
            ->orderBy('points_required')
            ->get(['name', 'points_required']);

        $threshold = (int) $this->settings->get('reward_near_threshold_percent') / 100;
        $near = [];

        foreach ($balances as $employeeId => $balance) {
            $next = $rules->first(fn (RewardRule $rule): bool => $rule->points_required > $balance);

            if ($next === null || $balance < $next->points_required * $threshold) {
                continue;
            }

            $near[] = [
                'name' => $names[$employeeId] ?? '—',
                'balance' => $balance,
                'rule' => $next->name,
                'missing' => $next->points_required - $balance,
            ];
        }

        usort($near, fn (array $first, array $second): int => $first['missing'] <=> $second['missing']);

        return array_slice($near, 0, self::NEAR_LIMIT);
    }

    /**
     * Rewards that are earned but not yet approved and paid.
     *
     * @return list<array{name: string, rule: string, status: string}>
     */
    private function pendingClaims(): array
    {
        return PointClaim::query()
            ->with(['employee', 'rule'])
            ->whereIn('status', [PointClaim::STATUS_ELIGIBLE, PointClaim::STATUS_REQUESTED])
            ->orderBy('id')
            ->limit(self::PENDING_LIST_LIMIT)
            ->get()
            ->map(fn (PointClaim $claim): array => [
                'name' => $claim->employee?->full_name ?? '—',
                'rule' => $claim->rule?->name ?? '—',
                'status' => $claim->status,
            ])
            ->values()
            ->all();
    }
}
