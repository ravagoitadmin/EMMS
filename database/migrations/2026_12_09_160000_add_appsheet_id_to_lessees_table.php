<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The lessees already in the AppSheet "lessees" tab: l_id => l_name. */
    private const FROM_APPSHEET = [
        'f4041d9a' => 'China energy',
        '8e71da45' => 'CH ASIA',
        '898757ee' => 'SAMSUNG ELECTRO',
        'e50dcb37' => 'EVERCON',
        'bbb99e7c' => 'NAIA TERMINAL',
        '777ea097' => 'LINDE',
        'd3b7109e' => 'ASEC',
        '25434ebb' => 'NMDC',
    ];

    public function up(): void
    {
        Schema::table('lessees', function (Blueprint $table): void {
            $table->string('appsheet_id', 20)->nullable()->unique();
        });

        // Inserted directly, so nothing is sent back to AppSheet: these rows came from there.
        foreach (self::FROM_APPSHEET as $appsheetId => $name) {
            if (DB::table('lessees')->where('appsheet_id', $appsheetId)->orWhere('company_name', $name)->doesntExist()) {
                DB::table('lessees')->insert(['appsheet_id' => $appsheetId, 'company_name' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('lessees', function (Blueprint $table): void {
            $table->dropUnique(['appsheet_id']);
            $table->dropColumn('appsheet_id');
        });
    }
};
