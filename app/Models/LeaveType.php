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

    /** The type as a schedule names it: «إجازة سنوية». */
    public function label(): string
    {
        return preg_match('/^[إا]جازة/u', $this->name) === 1 ? $this->name : 'إجازة '.$this->name;
    }

    /** The type in one word, for a whole month on one page: «سنوية». */
    public function shortLabel(): string
    {
        return trim((string) preg_replace('/^[إا]جازة/u', '', $this->name)) ?: $this->name;
    }

    /** Some types are left to the system admin; the others to anyone who approves leave. */
    public function canBeDecidedBy(User $user): bool
    {
        return $this->approver_role !== 'admin' || $user->hasRole('admin');
    }
}
