<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveType extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'code',
        'name',
        'unit',
        'has_balance',
        'requires_attachment',
        'approver_role',
        'color',
        'is_active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'has_balance' => 'boolean',
            'requires_attachment' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
