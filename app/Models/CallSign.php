<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CallSign extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'code',
        'sort_order',
        'is_active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
