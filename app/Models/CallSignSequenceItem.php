<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CallSignSequenceItem extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'call_sign_sequence_id',
        'call_sign_id',
        'position',
    ];

    /** @return BelongsTo<CallSign, $this> */
    public function callSign(): BelongsTo
    {
        return $this->belongsTo(CallSign::class);
    }
}
