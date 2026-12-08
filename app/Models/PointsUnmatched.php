<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An operation whose recorder has no linked employee. A supervisor assigns it or rejects it.
 */
class PointsUnmatched extends Model
{
    /** @var string */
    protected $table = 'points_unmatched';

    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_REJECTED = 'rejected';

    /** @var list<string> */
    protected $fillable = [
        'source_type',
        'source_id',
        'recorded_by',
        'operation_date',
        'reference',
        'status',
        'resolved_employee_id',
        'resolved_by',
        'resolved_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'operation_date' => 'date',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function resolvedEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'resolved_employee_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
