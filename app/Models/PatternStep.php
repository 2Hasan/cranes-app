<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatternStep extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'pattern_version_id',
        'position',
        'shift_type_id',
        'off_label',
    ];

    /** @return BelongsTo<PatternVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(PatternVersion::class, 'pattern_version_id');
    }

    /** @return BelongsTo<ShiftType, $this> */
    public function shiftType(): BelongsTo
    {
        return $this->belongsTo(ShiftType::class);
    }

    public function isOff(): bool
    {
        return $this->shift_type_id === null;
    }
}
