<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PointsTask extends Model
{
    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_TIRE_RETURN = 'tire_return';

    /** @var list<string> */
    protected $fillable = [
        'name',
        'description',
        'points',
        'source',
        'approves_automatically',
        'is_active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'approves_automatically' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
