<?php

namespace App\Services;

use App\Models\Crane;
use App\Models\ServicePlan;
use DateTimeInterface;
use Illuminate\Support\Carbon;

class ServiceSchedule
{
    public const STATE_NONE = 'none';

    public const STATE_OK = 'ok';

    public const STATE_SOON = 'soon';

    public const STATE_LATE = 'late';

    private const SOON_DAYS = 14;

    private const SOON_KM_RATIO = 0.1;

    /**
     * Status of every service plan of a crane, plus the most urgent plan.
     * The crane's state is the worst state of its plans.
     *
     * @return array{state: string, plans: list<array<string, mixed>>, urgent: ?array<string, mixed>}
     */
    public function for(Crane $crane): array
    {
        $crane->loadMissing('servicePlans.serviceRecords');

        $plans = $crane->servicePlans
            ->map(fn (ServicePlan $plan): array => $this->forPlan($plan, $crane))
            ->values()
            ->all();

        $urgent = $this->mostUrgent($plans);

        return [
            'state' => $urgent['state'] ?? self::STATE_NONE,
            'plans' => $plans,
            'urgent' => $urgent,
        ];
    }

    /**
     * Works out the next service due by date and/or by kilometres for one plan.
     * The latest periodic service of the plan stores the next due date and meter it was given;
     * without those, they come from the plan's interval.
     *
     * @return array<string, mixed>
     */
    public function forPlan(ServicePlan $plan, Crane $crane): array
    {
        $lastService = $plan->serviceRecords->first();

        $lastDate = $lastService?->performed_on ?? $plan->last_service_date;
        $lastKm = $lastService?->km ?? $plan->last_service_km;

        $nextDate = $this->nextDate($lastService?->next_service_date, $lastDate, $plan);
        $nextKm = $this->nextKm($lastService?->next_service_km, $lastKm, $plan);

        $dateState = self::STATE_NONE;
        $daysLeft = null;
        $dateProgress = null;

        if ($nextDate !== null) {
            $today = now()->startOfDay();
            $daysLeft = (int) $today->diffInDays($nextDate, false);
            $dateState = match (true) {
                $daysLeft < 0 => self::STATE_LATE,
                $daysLeft <= self::SOON_DAYS => self::STATE_SOON,
                default => self::STATE_OK,
            };

            if ($plan->interval_days) {
                // The cycle started one interval before the due date; progress is how far today is into it.
                $cycleStart = $nextDate->copy()->subDays($plan->interval_days);
                $dateProgress = $this->progress((int) $cycleStart->diffInDays($today, false), $plan->interval_days);
            }
        }

        $kmState = self::STATE_NONE;
        $kmLeft = null;
        $kmProgress = null;

        if ($nextKm !== null) {
            $kmLeft = $nextKm - $crane->current_km;
            $kmState = match (true) {
                $kmLeft < 0 => self::STATE_LATE,
                $kmLeft <= ($plan->interval_km ?? $nextKm) * self::SOON_KM_RATIO => self::STATE_SOON,
                default => self::STATE_OK,
            };

            if ($plan->interval_km) {
                // The cycle started one interval before the due meter.
                $kmProgress = $this->progress($crane->current_km - ($nextKm - $plan->interval_km), $plan->interval_km);
            }
        }

        return [
            'id' => $plan->getKey(),
            'name' => $plan->name,
            'interval_days' => $plan->interval_days,
            'interval_km' => $plan->interval_km,
            'last_date' => $lastDate?->toDateString(),
            'last_km' => $lastKm,
            'state' => $this->worst($dateState, $kmState),
            'date_state' => $dateState,
            'km_state' => $kmState,
            'next_date' => $nextDate?->toDateString(),
            'days_left' => $daysLeft,
            'next_km' => $nextKm,
            'km_left' => $kmLeft,
            'date_progress' => $dateProgress,
            'km_progress' => $kmProgress,
        ];
    }

    /**
     * Human text for a plan's status, e.g. "بعد 3 أيام · تجاوزت 1,082 كم".
     *
     * @param  array{days_left: ?int, km_left: ?int}  $schedule
     */
    public function summary(array $schedule): string
    {
        $parts = [];

        if ($schedule['days_left'] !== null) {
            $days = $schedule['days_left'];
            $parts[] = match (true) {
                $days < 0 => 'متأخرة '.$this->dayCount(-$days),
                $days === 0 => 'الصيانة اليوم',
                default => 'بعد '.$this->dayCount($days),
            };
        }

        if ($schedule['km_left'] !== null) {
            $km = $schedule['km_left'];
            $parts[] = $km < 0
                ? 'تجاوزت '.number_format(-$km).' كم'
                : 'بعد '.number_format($km).' كم';
        }

        return $parts !== [] ? implode(' · ', $parts) : 'لم تُحدد دورة الصيانة';
    }

    /**
     * The cycle of a service, e.g. "كل 90 يوم · كل 5,000 كم". Used for templates and plans.
     */
    public function intervalText(?int $days, ?int $km): string
    {
        $parts = array_filter([
            $days ? 'كل '.$days.' يوم' : null,
            $km ? 'كل '.number_format($km).' كم' : null,
        ]);

        return $parts !== [] ? implode(' / ', $parts) : 'بدون دورة';
    }

    /**
     * @param  list<array<string, mixed>>  $plans
     * @return ?array<string, mixed>
     */
    private function mostUrgent(array $plans): ?array
    {
        $urgent = null;

        foreach ($plans as $plan) {
            if ($urgent === null || $this->rank($plan['state']) > $this->rank($urgent['state'])) {
                $urgent = $plan;
            }
        }

        return $urgent;
    }

    private function nextDate(?DateTimeInterface $storedDate, ?DateTimeInterface $lastDate, ServicePlan $plan): ?Carbon
    {
        if ($storedDate !== null) {
            return Carbon::parse($storedDate)->startOfDay();
        }

        if ($lastDate !== null && $plan->interval_days) {
            return Carbon::parse($lastDate)->addDays($plan->interval_days)->startOfDay();
        }

        return null;
    }

    private function nextKm(?int $storedKm, ?int $lastKm, ServicePlan $plan): ?int
    {
        if ($storedKm !== null) {
            return $storedKm;
        }

        if ($lastKm !== null && $plan->interval_km) {
            return $lastKm + $plan->interval_km;
        }

        return null;
    }

    private function dayCount(int $days): string
    {
        return match (true) {
            $days === 1 => 'يوم',
            $days === 2 => 'يومين',
            $days >= 3 && $days <= 10 => $days.' أيام',
            default => $days.' يومًا',
        };
    }

    /** Share of the service cycle already used, between 0 and 1. */
    private function progress(int $used, int $span): float
    {
        if ($span <= 0) {
            return 0.0;
        }

        return max(0, min(1, $used / $span));
    }

    private function worst(string $first, string $second): string
    {
        return $this->rank($first) >= $this->rank($second) ? $first : $second;
    }

    private function rank(string $state): int
    {
        return [self::STATE_NONE => 0, self::STATE_OK => 1, self::STATE_SOON => 2, self::STATE_LATE => 3][$state];
    }
}
