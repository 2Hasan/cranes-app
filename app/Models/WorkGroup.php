<?php

namespace App\Models;

use Database\Factories\WorkGroupFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[UseFactory(WorkGroupFactory::class)]
class WorkGroup extends Model
{
    /** @use HasFactory<WorkGroupFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $table = 'work_groups';

    /** @var list<string> */
    protected $fillable = [
        'name',
        'is_active',
        'max_concurrent_leaves',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<EmployeeGroupAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(EmployeeGroupAssignment::class);
    }
}
