<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the work was actually requested, which may be before it was entered in EMS (nights, weekends, holidays).
 * wo_created_dt stays the moment it was entered. Existing work orders get their entry time.
 */
return new class extends Migration
{
    public function up(): void
    {
        // MariaDB DDL is not transactional: let a run that stopped halfway resume.
        if (! Schema::hasColumn('work_orders', 'wo_requested_dt')) {
            Schema::table('work_orders', function (Blueprint $table): void {
                $table->dateTime('wo_requested_dt')->nullable()->after('wo_created_dt')->index();
            });
        }

        DB::table('work_orders')->whereNull('wo_requested_dt')->update(['wo_requested_dt' => DB::raw('wo_created_dt')]);
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table): void {
            $table->dropIndex(['wo_requested_dt']);
            $table->dropColumn('wo_requested_dt');
        });
    }
};
