<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Leave rewards approved while their rule had no days took the points and added nothing. The rules that have their
 * days now add them here, once: the key is the one the approval itself uses.
 */
return new class extends Migration
{
    private const CLAIM = 'App\\Models\\PointClaim';

    public function up(): void
    {
        $extraLeave = DB::table('leave_types')->where('code', 'extra')->value('id');

        $claims = DB::table('point_claims')
            ->join('reward_rules', 'reward_rules.id', '=', 'point_claims.reward_rule_id')
            ->where('point_claims.status', 'approved')
            ->where('reward_rules.reward_type', 'leave_days')
            ->where('reward_rules.reward_days', '>=', 1)
            ->whereNotExists(fn (Builder $credits) => $credits
                ->from('leave_ledger_entries')
                ->where('source_type', self::CLAIM)
                ->whereColumn('source_id', 'point_claims.id')
                ->where('kind', 'reward_credit'))
            ->orderBy('point_claims.id')
            ->get(['point_claims.id', 'point_claims.employee_id', 'point_claims.decided_by', 'reward_rules.name', 'reward_rules.reward_days', 'reward_rules.leave_type_id']);

        foreach ($claims as $claim) {
            DB::table('leave_ledger_entries')->insertOrIgnore([
                'employee_id' => $claim->employee_id,
                'leave_type_id' => $claim->leave_type_id ?? $extraLeave,
                'entry_date' => now()->toDateString(),
                'kind' => 'reward_credit',
                'amount' => $claim->reward_days,
                'reason' => 'مكافأة نقاط: '.$claim->name,
                'source_type' => self::CLAIM,
                'source_id' => $claim->id,
                'idempotency_key' => "claim:{$claim->id}:credit",
                'created_by' => $claim->decided_by,
                'created_at' => now(),
            ]);
        }
    }

    /** The ledger is append-only, so what was added stays. */
    public function down(): void {}
};
