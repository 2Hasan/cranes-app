<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeePatternOverride extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'pattern_version_id',
        'anchor_date',
        'starts_on',
        'ends_on',
        'reason',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'anchor_date' => 'date',
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<PatternVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(PatternVersion::class, 'pattern_version_id');
    }
}
