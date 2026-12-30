<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the duties sheet prints besides the roster: the username of each employee, and the vehicle and street of each call
 * sign. The signs in use get theirs from the sheet the owner made by hand; the rest is set on the page of the signs.
 */
return new class extends Migration
{
    private const VEHICLES = ['س' => 'سطحة', 'ش' => 'شوكية'];

    /** The street by the number of the sign. */
    private const STREETS = [
        1 => self::KHALIFA,
        3 => self::KHALIFA,
        4 => self::ISA,
        5 => self::ISA,
    ];

    private const KHALIFA = 'شارع الشيخ خليفة بن سلمان ( مكان التوقف دوار 17 )';

    private const ISA = 'شارع الشيخ عيسى بن سلمان';

    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('system_username', 60)->nullable()->after('phone');
        });

        Schema::table('call_signs', function (Blueprint $table) {
            $table->string('vehicle', 60)->nullable()->after('code');
            $table->string('street', 200)->nullable()->after('vehicle');
        });

        foreach (DB::table('call_signs')->pluck('code', 'id') as $id => $code) {
            $plain = strtr(preg_replace('/\s+/u', '', $code), array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], range(0, 9)));

            if (preg_match('/^(س|ش)(\d+)$/u', $plain, $parts) !== 1) {
                continue;
            }

            DB::table('call_signs')->where('id', $id)->update([
                'vehicle' => self::VEHICLES[$parts[1]]." ( {$parts[2]} )",
                'street' => self::STREETS[(int) $parts[2]] ?? null,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('call_signs', function (Blueprint $table) {
            $table->dropColumn(['vehicle', 'street']);
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('system_username');
        });
    }
};
