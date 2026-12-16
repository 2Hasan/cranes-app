<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RosterVersion extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_APPROVED = 'approved';

    /** @var list<string> */
    protected $fillable = [
        'roster_id',
        'version_no',
        'status',
        'reason',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Roster, $this> */
    public function roster(): BelongsTo
    {
        return $this->belongsTo(Roster::class);
    }

    /** @return HasMany<RosterEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(RosterEntry::class);
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    /**
     * The published schedule: the newest approved version of each roster. Older approved versions are history.
     *
     * @return list<int>
     */
    public static function publishedIds(): array
    {
        return self::query()
            ->where('status', self::STATUS_APPROVED)
            ->orderBy('version_no')
            ->pluck('id', 'roster_id')
            ->values()
            ->all();
    }

    /**
     * One version per roster, so a shift is counted once however many versions hold it: the published one, or the
     * newest draft of a roster that was never approved.
     *
     * @return list<int>
     */
    public static function currentIds(): array
    {
        return self::query()
            ->orderByRaw('case when status = ? then 1 else 0 end', [self::STATUS_APPROVED])
            ->orderBy('version_no')
            ->pluck('id', 'roster_id')
            ->values()
            ->all();
    }
}
