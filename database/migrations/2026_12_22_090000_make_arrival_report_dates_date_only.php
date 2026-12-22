<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Date pulled out" and "Date arrived at yard" are dates, without a time, as on the paper form. The time of day
     * on reports already saved is dropped; the trip keeps its own time out and time in.
     */
    public function up(): void
    {
        Schema::table('arrival_reports', function (Blueprint $table): void {
            $table->date('pulled_out_at')->nullable()->change();
            $table->date('arrived_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('arrival_reports', function (Blueprint $table): void {
            $table->dateTime('pulled_out_at')->nullable()->change();
            $table->dateTime('arrived_at')->nullable()->change();
        });
    }
};
