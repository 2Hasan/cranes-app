<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A task or note for someone on one day. The sheet writes it under their name, whatever shift they are on that day.
 */
class DayNote extends Model
{
    public const MAX_LENGTH = 200;

    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'work_date',
        'body',
        'created_by',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'work_date' => 'date',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }
}
