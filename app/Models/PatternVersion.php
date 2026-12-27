<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PatternVersion extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'pattern_id',
        'version_no',
        'locked',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'locked' => 'boolean',
        ];
    }

    /** @return BelongsTo<Pattern, $this> */
    public function pattern(): BelongsTo
    {
        return $this->belongsTo(Pattern::class);
    }

    /** @return list<string> What each day of the cycle is called, in order. */
    public function dayNames(): array
    {
        return $this->steps
            ->map(fn (PatternStep $step): string => $step->shiftType->name ?? $step->off_label ?? RosterEntry::REST)
            ->values()
            ->all();
    }

    /** @return HasMany<PatternStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(PatternStep::class)->orderBy('position');
    }
}
