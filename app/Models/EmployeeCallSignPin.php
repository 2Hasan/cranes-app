<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeCallSignPin extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'call_sign_id',
        'enabled',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
        ];
    }

    /** @return BelongsTo<CallSign, $this> */
    public function callSign(): BelongsTo
    {
        return $this->belongsTo(CallSign::class);
    }
}
