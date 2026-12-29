<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('work_orders') || Schema::hasColumn('work_orders', 'wo_completion_draft')) {
            return;
        }

        Schema::table('work_orders', function (Blueprint $table): void {
            $table->json('wo_completion_draft')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('work_orders', 'wo_completion_draft')) {
            return;
        }

        Schema::table('work_orders', function (Blueprint $table): void {
            $table->dropColumn('wo_completion_draft');
        });
    }
};
