<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class LeaveType extends Model
{
    /** For days off that were worked. */
    public const COMPENSATORY = 'compensatory';

    /** For rewards and what the management grants. */
    public const EXTRA = 'extra';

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

    /** @param  Builder<LeaveType>  $query  The balances of days owed to someone, the compensatory one first. */
    public function scopeOwed(Builder $query): void
    {
        $query->whereIn('code', [self::COMPENSATORY, self::EXTRA])
            ->where('has_balance', true)
            ->where('is_active', true)
            ->orderBy('code');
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
