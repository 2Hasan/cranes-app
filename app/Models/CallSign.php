<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CallSign extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'code',
        'vehicle',
        'street',
        'sort_order',
        'is_active',
        'is_fixed',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_fixed' => 'boolean',
        ];
    }
}
