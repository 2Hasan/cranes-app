<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GroupPattern extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'work_group_id',
        'pattern_version_id',
        'anchor_date',
        'starts_on',
        'created_by',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'anchor_date' => 'date',
            'starts_on' => 'date',
        ];
    }

    /** @return BelongsTo<WorkGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(WorkGroup::class, 'work_group_id');
    }

    /** @return BelongsTo<PatternVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(PatternVersion::class, 'pattern_version_id');
    }
}
