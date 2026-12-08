<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A call sign used in a worked shift. One row per roster entry, so a shift is counted once.
 */
class CallSignUsage extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'roster_entry_id',
        'employee_id',
        'call_sign_id',
        'work_group_id',
        'work_date',
        'committed_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'committed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<CallSign, $this> */
    public function callSign(): BelongsTo
    {
        return $this->belongsTo(CallSign::class);
    }

    /** @return BelongsTo<RosterEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(RosterEntry::class, 'roster_entry_id');
    }
}
