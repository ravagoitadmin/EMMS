<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inspection checklist templates, maintained in EMS and sent to the AppSheet "checklists" / "checklist_items" tabs.
 * appsheet_id is the row key in AppSheet (chk_id / chki_id), kept when templates are imported from the sheet so
 * inspections created before keep pointing to the right template.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inspection_checklists', function (Blueprint $table) {
            $table->id();
            $table->string('appsheet_id', 32)->unique();
            $table->string('name');
            $table->string('type', 10)->default('poi');
            $table->string('department_code', 20)->index();
            $table->string('push_state', 10)->nullable()->index();
            $table->text('push_error')->nullable();
            $table->timestamp('pushed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('inspection_checklist_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inspection_checklist_id')->constrained()->cascadeOnDelete();
            $table->string('appsheet_id', 32)->unique();
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->index(['inspection_checklist_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inspection_checklist_items');
        Schema::dropIfExists('inspection_checklists');
    }
};
