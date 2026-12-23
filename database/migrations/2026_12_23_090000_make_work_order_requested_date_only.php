<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A work order's "Date Requested" is a date, without a time. The time of day on work orders already saved is
     * dropped; when each was entered into EMS (wo_created_dt) keeps its time.
     */
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table): void {
            $table->date('wo_requested_dt')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table): void {
            $table->dateTime('wo_requested_dt')->nullable()->change();
        });
    }
};
