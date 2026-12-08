<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShiftType extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'code',
        'name',
        'starts_at',
        'ends_at',
        'color',
        'is_active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * Length of the shift in minutes. A shift that ends at or before its start time crosses midnight.
     */
    public function durationMinutes(): int
    {
        $start = (int) substr((string) $this->starts_at, 0, 2) * 60 + (int) substr((string) $this->starts_at, 3, 2);
        $end = (int) substr((string) $this->ends_at, 0, 2) * 60 + (int) substr((string) $this->ends_at, 3, 2);

        return (($end - $start) % 1440 + 1440) % 1440;
    }
}
