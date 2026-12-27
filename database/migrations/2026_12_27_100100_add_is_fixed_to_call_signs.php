<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Which call signs are on every shift. The three the owner named are fixed from the start; the rest is set on the page. */
return new class extends Migration
{
    /** @var list<list<string>> Each sign, with the one taken in its place when the list does not have it. */
    private const NAMED = [['س1'], ['ش3'], ['ش5', 'س5']];

    public function up(): void
    {
        Schema::table('call_signs', function (Blueprint $table) {
            $table->boolean('is_fixed')->default(false)->after('is_active');
        });

        $ids = DB::table('call_signs')->pluck('code', 'id')
            ->map(fn (string $code): string => strtr(preg_replace('/\s+/u', '', $code), ['١' => '1', '٣' => '3', '٥' => '5']))
            ->flip();

        foreach (self::NAMED as $codes) {
            $id = collect($codes)->map(fn (string $code): ?int => $ids->get($code))->first(fn (?int $id): bool => $id !== null);

            DB::table('call_signs')->where('id', $id)->update(['is_fixed' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('call_signs', function (Blueprint $table) {
            $table->dropColumn('is_fixed');
        });
    }
};
