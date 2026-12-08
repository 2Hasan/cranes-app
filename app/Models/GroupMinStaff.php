<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GroupMinStaff extends Model
{
    /** @var string */
    protected $table = 'group_min_staff';

    /** @var list<string> */
    protected $fillable = [
        'work_group_id',
        'shift_type_id',
        'minimum',
    ];

    /** @return BelongsTo<WorkGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(WorkGroup::class, 'work_group_id');
    }

    /** @return BelongsTo<ShiftType, $this> */
    public function shiftType(): BelongsTo
    {
        return $this->belongsTo(ShiftType::class);
    }
}
