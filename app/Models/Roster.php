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

    /**
     * The group's roster that counts for this period. A period could once be made twice, which left two rosters for one
     * group: the approved one counts, or else the newest.
     */
    public function inUse(): self
    {
        return $this->samePeriod()
            ->where('work_group_id', $this->work_group_id)
            ->withExists(['versions as is_published' => fn (Builder $versions) => $versions->where('status', RosterVersion::STATUS_APPROVED)])
            ->orderByDesc('is_published')
            ->orderByDesc('id')
            ->firstOrFail();
    }

    /** The version in use, or null when the roster was never approved. */
    public function publishedVersion(): ?RosterVersion
    {
        return $this->versions()->where('status', RosterVersion::STATUS_APPROVED)->orderByDesc('version_no')->first();
    }

    public function latestVersion(): ?RosterVersion
    {
        return $this->versions()->orderByDesc('version_no')->first();
    }
}
