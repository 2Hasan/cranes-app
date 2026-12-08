<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Pattern extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'name',
        'is_active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<PatternVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(PatternVersion::class);
    }
}
