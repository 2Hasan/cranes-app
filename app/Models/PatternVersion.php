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

    /** @return HasMany<PatternStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(PatternStep::class)->orderBy('position');
    }
}
