<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * One rule engine for every check: roster generation, manual edits, transfers, covers and leave cancellation.
 *
 * A finding is either a block (rest too short, forbidden transition) or a warning (too many consecutive days).
 * Warnings can be overridden by a supervisor with a written reason; blocks cannot.
 */
class RestRuleEngine
{
    public const SEVERITY_BLOCK = 'block';

    public const SEVERITY_WARNING = 'warning';

    public function __construct(private WorkforceSettings $settings) {}

    /**
     * @param  list<array{start: CarbonInterface, end: CarbonInterface, code: string, label: string, date: string}>  $shifts  Working shifts of one employee, in any order.
     * @return list<array{type: string, severity: string, date: string, message: string}>
     */
    public function check(array $shifts): array
    {
        usort($shifts, fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        $findings = [];
        $minRestHours = (float) $this->settings->get('rest_min_hours');
        $forbidden = (array) $this->settings->get('forbidden_transitions');
        $maxConsecutive = (int) $this->settings->get('max_consecutive_days');

        $consecutive = 0;
        $previous = null;
        $previousDate = null;

        foreach ($shifts as $shift) {
            $shiftDate = $shift['date'];
            $isNextDay = $previousDate !== null && $previousDate->addDay()->toDateString() === $shiftDate;
            // A transition is direct when no day without work lies between the two shifts.
            $isDirect = $isNextDay || $previousDate?->toDateString() === $shiftDate;

            if ($previous !== null) {
                $gapHours = $previous['end']->diffInMinutes($shift['start'], false) / 60;

                if ($gapHours < $minRestHours) {
                    $findings[] = [
                        'type' => 'rest',
                        'severity' => self::SEVERITY_BLOCK,
                        'date' => $shiftDate,
                        'message' => 'الراحة بين النوبتين '.ArabicCount::hours($gapHours).'، والحد الأدنى '.ArabicCount::hours($minRestHours).'.',
                    ];
                }

                foreach ($forbidden as $rule) {
                    if ($isDirect && ($rule['from'] ?? null) === $previous['code'] && ($rule['to'] ?? null) === $shift['code']) {
                        $findings[] = [
                            'type' => 'forbidden_transition',
                            'severity' => self::SEVERITY_BLOCK,
                            'date' => $shiftDate,
                            'message' => "لا يجوز الانتقال من {$previous['label']} إلى {$shift['label']} مباشرة.",
                        ];
                    }
                }
            }

            $consecutive = $isNextDay ? $consecutive + 1 : 1;

            if ($consecutive > $maxConsecutive) {
                $findings[] = [
                    'type' => 'consecutive_days',
                    'severity' => self::SEVERITY_WARNING,
                    'date' => $shiftDate,
                    'message' => "عدد أيام العمل المتتالية {$consecutive}، والحد الأقصى {$maxConsecutive}.",
                ];
            }

            $previous = $shift;
            $previousDate = CarbonImmutable::parse($shiftDate);
        }

        return $findings;
    }

    /** True when any finding is a block. */
    public function hasBlock(array $findings): bool
    {
        return collect($findings)->contains(fn (array $finding): bool => $finding['severity'] === self::SEVERITY_BLOCK);
    }
}
