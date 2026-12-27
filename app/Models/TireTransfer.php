<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TireTransfer extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'from_site_id',
        'to_site_id',
        'tire_owner_id',
        'quantity',
        'handled_by',
        'moved_at',
        'note',
        'created_by',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'moved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<TireOwner, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(TireOwner::class, 'tire_owner_id');
    }

    /** @return BelongsTo<Site, $this> */
    public function fromSite(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'from_site_id');
    }

    /** @return BelongsTo<Site, $this> */
    public function toSite(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'to_site_id');
    }

    /**
     * Those who took the tires. Transfers recorded when the name was typed have none.
     *
     * @return BelongsToMany<Employee, $this>
     */
    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class)->withTrashed();
    }

    /** @return HasMany<TireReturn, $this> */
    public function returns(): HasMany
    {
        return $this->hasMany(TireReturn::class, 'tire_transfer_id');
    }
}
