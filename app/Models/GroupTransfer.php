<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Transfer log: one row per confirmed move between groups. Never edited or deleted.
 */
class GroupTransfer extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'from_group_id',
        'to_group_id',
        'effective_on',
        'reason',
        'kept_personal_pattern',
        'approved_by',
        'warnings',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'effective_on' => 'date',
            'kept_personal_pattern' => 'boolean',
            'warnings' => 'array',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<WorkGroup, $this> */
    public function fromGroup(): BelongsTo
    {
        return $this->belongsTo(WorkGroup::class, 'from_group_id');
    }

    /** @return BelongsTo<WorkGroup, $this> */
    public function toGroup(): BelongsTo
    {
        return $this->belongsTo(WorkGroup::class, 'to_group_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
