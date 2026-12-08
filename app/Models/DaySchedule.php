<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DaySchedule extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'starts_at',
        'ends_at',
        'working_weekdays',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'working_weekdays' => 'array',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** Whether the employee works on the given date (by weekday, 0 = Sunday). */
    public function worksOn(CarbonImmutable $day): bool
    {
        return in_array($day->dayOfWeek, array_map('intval', $this->working_weekdays ?? []), true);
    }

    /**
     * The start and end of the working day on a date.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable}
     */
    public function windowOn(CarbonImmutable $day): array
    {
        $start = CarbonImmutable::parse($day->toDateString().' '.$this->starts_at);
        $end = CarbonImmutable::parse($day->toDateString().' '.$this->ends_at);

        if ($end->lte($start)) {
            $end = $end->addDay();
        }

        return ['start' => $start, 'end' => $end];
    }
}
