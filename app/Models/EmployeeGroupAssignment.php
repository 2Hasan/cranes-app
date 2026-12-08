<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeGroupAssignment extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'work_group_id',
        'starts_on',
        'ends_on',
        'reason',
        'approved_by',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<WorkGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(WorkGroup::class, 'work_group_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
