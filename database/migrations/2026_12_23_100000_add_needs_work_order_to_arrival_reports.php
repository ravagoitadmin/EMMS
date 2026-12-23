<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether the departments an arrival report is sent to have to answer it, or only receive it for information.
     * Reports already made all asked for an answer.
     */
    public function up(): void
    {
        Schema::table('arrival_reports', function (Blueprint $table): void {
            $table->boolean('needs_work_order')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('arrival_reports', function (Blueprint $table): void {
            $table->dropColumn('needs_work_order');
        });
    }
};
