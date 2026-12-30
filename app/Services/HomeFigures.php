<?php

namespace App\Services;

use App\Enums\CraneStatus;
use App\Enums\EmployeeStatus;
use App\Enums\FaultSeverity;
use App\Enums\FaultStatus;
use App\Enums\WorkType;
use App\Models\CoverAssignment;
use App\Models\Crane;
use App\Models\Employee;
use App\Models\Fault;
use App\Models\LeaveRequest;
use App\Models\Roster;
use App\Models\ShiftType;
use App\Models\User;
use App\Models\WorkGroup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** The figures of the home page. */
class HomeFigures
{
    /** How many days before the roster ends the next one is asked for. */
    private const NEXT_ROSTER_DAYS = 7;

    public function __construct(
        private DailySheet $sheet,
        private Schedule $schedule,
        private ServiceSchedule $service,
    ) {}

    /**
     * The day at work and where it has got to. A day begins with the first of its main shifts, so the hours after
     * midnight still belong to the day before.
     *
     * @return array{
     *     date: string, weekday: string, label: string, began: CarbonImmutable, elapsed: int, minutes: int,
     *     shifts: list<array{code: string, name: string, hours: string, groups: string, people: int, from: int, minutes: int, lane: int}>,
     *     has_roster: bool, away: list<array{name: string, type: string, until: string}>
     * }
     */
    public function today(): array
    {
        $now = CarbonImmutable::now();
        $types = ShiftType::query()->where('is_active', true)->orderBy('starts_at')->get()->keyBy('id');
        $first = $types->reject->isExtra()->first() ?? $types->first();
        $midnight = $now->startOfDay();
        $day = $now->lt($midnight->addMinutes($first?->startMinute() ?? 0)) ? $midnight->subDay() : $midnight;
        $sheet = $this->sheet->build($day);
        $shown = $types->only(array_column($sheet['shifts'], 'id'));
        $begins = (int) $shown->min(fn (ShiftType $type): int => $type->startMinute());
        $began = $day->addMinutes($begins);
        $lanes = $this->lanes($shown);

        return [
            'date' => $sheet['date'],
            'weekday' => $sheet['weekday'],
            'label' => $sheet['date_label'],
            'began' => $began,
            'elapsed' => (int) $began->diffInMinutes($now),
            'minutes' => (int) $shown->max(fn (ShiftType $type): int => $type->startMinute() + $type->durationMinutes()) - $begins,
            'shifts' => array_map(fn (array $shift): array => [
                'code' => $shift['code'],
                'name' => $shift['name'],
                'hours' => $shift['hours'],
                'groups' => $shift['groups'],
                'people' => count($shift['people']),
                'from' => $types[$shift['id']]->startMinute() - $begins,
                'minutes' => $types[$shift['id']]->durationMinutes(),
                'lane' => $lanes[$shift['id']],
            ], $sheet['shifts']),
            'has_roster' => $sheet['has_roster'],
            // Under the date at the top of the page, so the new day's from midnight on.
            'away' => $this->schedule->leaves($now->startOfDay(), $now->startOfDay())
                ->sortBy(fn (LeaveRequest $leave): string => (string) $leave->employee?->full_name)
                ->map(fn (LeaveRequest $leave): array => [
                    'name' => (string) $leave->employee?->full_name,
                    'type' => $leave->leaveType->label(),
                    'until' => $leave->ends_on->format('j/n'),
                ])->values()->all(),
        ];
    }

    /**
     * The line each shift is drawn on, so that no two at the same time share one. The main shifts come first, which
     * keeps the day whole on the first line and puts the extra ones under it.
     *
     * @param  Collection<int, ShiftType>  $types
     * @return array<int, int> By the id of the shift.
     */
    private function lanes(Collection $types): array
    {
        $lanes = [];
        $taken = [];

        foreach ($types->sortBy(fn (ShiftType $type): bool => $type->isExtra()) as $type) {
            $from = $type->startMinute();
            $to = $from + $type->durationMinutes();
            $lane = 0;

            while (collect($taken[$lane] ?? [])->contains(fn (array $other): bool => $from < $other[1] && $other[0] < $to)) {
                $lane++;
            }

            $taken[$lane][] = [$from, $to];
            $lanes[$type->getKey()] = $lane;
        }

        return $lanes;
    }

    /** @return array{active: int, shift: int, day: int, overtime_days: int} */
    public function people(): array
    {
        $today = CarbonImmutable::today();
        $active = Employee::query()->where('status', EmployeeStatus::Active)
            ->selectRaw('work_type, count(*) as total')->groupBy('work_type')->toBase()->pluck('total', 'work_type');

        return [
            'active' => (int) $active->sum(),
            'shift' => (int) $active->get(WorkType::Shift->value, 0),
            'day' => (int) $active->get(WorkType::Day->value, 0),
            // A day of overtime is one person covering on one date, however many shifts.
            'overtime_days' => CoverAssignment::query()
                ->approved()
                ->whereDate('work_date', '>=', $today->startOfMonth()->toDateString())
                ->whereDate('work_date', '<=', $today->endOfMonth()->toDateString())
                ->get(['employee_id', 'work_date'])
                ->unique(fn (CoverAssignment $cover): string => $cover->employee_id.'|'.$cover->work_date->toDateString())
                ->count(),
        ];
    }

    /** @return array{total: int, working: int, maintenance: int, stopped: int, soon: int, late: int, faults: int} */
    public function cranes(User $user): array
    {
        $cranes = Crane::query()->visibleTo($user)->get();
        $states = $cranes->countBy(fn (Crane $crane): string => $this->service->for($crane)['state']);
        $statuses = $cranes->countBy(fn (Crane $crane): string => $crane->status->value);

        return [
            'total' => $cranes->count(),
            'working' => $statuses->get(CraneStatus::Working->value, 0),
            'maintenance' => $statuses->get(CraneStatus::UnderMaintenance->value, 0),
            'stopped' => $statuses->get(CraneStatus::Stopped->value, 0),
            'soon' => $states->get(ServiceSchedule::STATE_SOON, 0),
            'late' => $states->get(ServiceSchedule::STATE_LATE, 0),
            'faults' => Fault::query()
                ->whereIn('crane_id', $cranes->modelKeys())
                ->whereIn('status', [FaultStatus::Open, FaultStatus::InProgress])
                ->whereIn('severity', [FaultSeverity::High, FaultSeverity::Critical])
                ->count(),
        ];
    }

    /**
     * The rosters with something not approved yet, one for each period whatever the number of groups.
     *
     * @return Collection<int, Roster>
     */
    public function rostersToApprove(): Collection
    {
        return $this->currentRosters()
            ->filter(fn (Roster $roster): bool => ! $roster->versions->sortBy('version_no')->last()->isApproved())
            ->unique(fn (Roster $roster): string => $roster->period_start->toDateString().'|'.$roster->period_end->toDateString())
            ->values();
    }

    /** What is missing from the schedule: no roster for today, or the current one is about to end with none after it. */
    public function scheduleGap(): ?string
    {
        $today = CarbonImmutable::today();
        $end = $this->currentRosters()->max(fn (Roster $roster): string => $roster->period_end->toDateString());

        if ($end === null) {
            return WorkGroup::query()->where('is_active', true)->exists() ? 'لا يوجد جدول نوبات لهذا اليوم' : null;
        }

        $end = CarbonImmutable::parse($end);

        return $today->diffInDays($end) <= self::NEXT_ROSTER_DAYS
            ? 'الجدول ينتهي في '.$end->format('j/n').' ولم يُنشأ الجدول التالي'
            : null;
    }

    /** @return Collection<int, Roster> The rosters that have not ended. */
    private function currentRosters(): Collection
    {
        return Roster::query()
            ->whereDate('period_end', '>=', CarbonImmutable::today()->toDateString())
            ->whereHas('versions')
            ->with('versions')
            ->orderBy('period_start')
            ->orderBy('id')
            ->get();
    }
}
