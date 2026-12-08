<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

class AuditLogger
{
    /** Fields whose values never reach the audit log. */
    private const MASKED_FIELDS = ['password', 'remember_token'];

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(
        string $action,
        ?Model $subject = null,
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
    ): AuditLog {
        [$before, $after] = $this->changedOnly($before, $after);

        return AuditLog::create([
            'user_id' => auth()->id(),
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'ip_address' => request()?->ip(),
            'created_at' => now(),
        ]);
    }

    /**
     * Keeps only the fields that differ between the two snapshots, masking sensitive ones.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null}
     */
    private function changedOnly(?array $before, ?array $after): array
    {
        if ($before === null || $after === null) {
            return [$this->masked($before), $this->masked($after)];
        }

        $changedKeys = array_keys(array_filter(
            array_merge($before, $after),
            fn (mixed $value, string $key): bool => ($before[$key] ?? null) !== ($after[$key] ?? null),
            ARRAY_FILTER_USE_BOTH,
        ));

        return [
            $this->masked(array_intersect_key($before, array_flip($changedKeys))),
            $this->masked(array_intersect_key($after, array_flip($changedKeys))),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private function masked(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        foreach (self::MASKED_FIELDS as $field) {
            if (array_key_exists($field, $values)) {
                $values[$field] = '••••';
            }
        }

        return $values;
    }
}
