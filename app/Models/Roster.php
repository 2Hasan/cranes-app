<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Roster extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'work_group_id',
        'period_start',
        'period_end',
        'created_by',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
        ];
    }

    /** @return BelongsTo<WorkGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(WorkGroup::class, 'work_group_id');
    }

    /** @return HasMany<RosterVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(RosterVersion::class);
    }

    /** Entries of every version of this roster. */
    public function entries(): HasManyThrough
    {
        return $this->hasManyThrough(RosterEntry::class, RosterVersion::class, 'roster_id', 'roster_version_id');
    }

    /**
     * The rosters of every group for exactly this period, this one among them. The user sees them as one roster.
     *
     * @return Builder<Roster>
     */
    public function samePeriod(): Builder
    {
        return self::query()
            ->whereDate('period_start', $this->period_start->toDateString())
            ->whereDate('period_end', $this->period_end->toDateString());
    }

    public function latestVersion(): ?RosterVersion
    {
        return $this->versions()->orderByDesc('version_no')->first();
    }
}
