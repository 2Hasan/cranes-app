<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;

class WorkforceSettings
{
    /**
     * Default values. The panel overrides them; nothing else in the code hardcodes them.
     *
     * @var array<string, mixed>
     */
    public const DEFAULTS = [
        'rest_min_hours' => 10,
        'forbidden_transitions' => [['from' => 'last_night', 'to' => 'day']],
        'max_consecutive_days' => 6,
        'leave_year_start' => '01-01',
        'annual_leave_days' => 30,
        // 0 is no cap. Not the older leave_carry_over_cap_days, whose saved 10 would still drop balances.
        'leave_carry_over_max_days' => 0,
        'default_concurrent_leave_limit' => 2,
        'reward_near_threshold_percent' => 80,
        'call_sign_mode' => 'per_employee',
        'call_sign_duplicate_rule' => true,
    ];

    public function __construct(private AuditLogger $audit) {}

    public function get(string $key): mixed
    {
        $setting = Setting::query()->where('key', $key)->first();

        return $setting !== null ? $setting->value['value'] ?? null : self::DEFAULTS[$key] ?? null;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        $stored = Setting::query()->pluck('value', 'key')
            ->map(fn (mixed $value): mixed => is_array($value) ? ($value['value'] ?? null) : $value)
            ->all();

        return array_merge(self::DEFAULTS, $stored);
    }

    /**
     * Saves changed values in one transaction and writes one audit entry with the before and after values.
     *
     * @param  array<string, mixed>  $values
     */
    public function save(array $values, ?string $reason = null): void
    {
        $before = $this->all();

        DB::transaction(function () use ($values): void {
            foreach ($values as $key => $value) {
                if (! array_key_exists($key, self::DEFAULTS)) {
                    continue;
                }

                Setting::query()->updateOrCreate(['key' => $key], ['value' => ['value' => $value]]);
            }
        });

        $this->audit->record(
            action: 'settings.update',
            before: $before,
            after: array_merge($before, array_intersect_key($values, self::DEFAULTS)),
            reason: $reason,
        );
    }
}
