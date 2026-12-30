<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShiftType extends Model
{
    /** The three shifts that make up a day. Any other is an extra one that runs beside them. */
    public const MAIN_CODES = ['day', 'first_night', 'last_night'];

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

    /** The shift in one or two characters, for a whole month on one page. */
    public function shortLabel(): string
    {
        return match ($this->code) {
            'day' => 'ن',
            'first_night' => 'ل1',
            'last_night' => 'ل2',
            default => mb_substr($this->name, 0, 3),
        };
    }

    public function isExtra(): bool
    {
        return ! in_array($this->code, self::MAIN_CODES, true);
    }

    /**
     * Length of the shift in minutes. A shift that ends at or before its start time crosses midnight.
     */
    public function durationMinutes(): int
    {
        return (($this->minuteOfDay($this->ends_at) - $this->startMinute()) % 1440 + 1440) % 1440;
    }

    /** How many minutes after midnight the shift begins. */
    public function startMinute(): int
    {
        return $this->minuteOfDay($this->starts_at);
    }

    private function minuteOfDay(?string $time): int
    {
        return (int) substr((string) $time, 0, 2) * 60 + (int) substr((string) $time, 3, 2);
    }
}
