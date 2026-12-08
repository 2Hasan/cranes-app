<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CallSignSequence extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'work_group_id',
    ];

    /** @return BelongsTo<WorkGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(WorkGroup::class, 'work_group_id');
    }

    /** @return HasMany<CallSignSequenceItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CallSignSequenceItem::class)->orderBy('position');
    }
}
