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
    /** Short name: the generated one is longer than MySQL / MariaDB's 64 characters. */
    private const ORDER_INDEX = 'checklist_items_order_index';

    /**
     * Safe to run again after a run that stopped halfway (MySQL does not roll back table changes).
     */
    public function up(): void
    {
        if (! Schema::hasTable('inspection_checklists')) {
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
        }

        if (! Schema::hasTable('inspection_checklist_items')) {
            Schema::create('inspection_checklist_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('inspection_checklist_id')->constrained()->cascadeOnDelete();
                $table->string('appsheet_id', 32)->unique();
                $table->string('name');
                $table->unsignedInteger('sort_order')->default(0);
            });
        }

        if (! Schema::hasIndex('inspection_checklist_items', self::ORDER_INDEX)) {
            Schema::table('inspection_checklist_items', function (Blueprint $table) {
                $table->index(['inspection_checklist_id', 'sort_order'], self::ORDER_INDEX);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inspection_checklist_items');
        Schema::dropIfExists('inspection_checklists');
    }
};
