<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Maintenance inspections are no longer only closed copies from AppSheet: managers create and cancel them in EMS
 * (sent to AppSheet), and every inspection, open or closed, is refreshed from the sheet every minute.
 *
 *  - appsheet_id: the inspection's row key in AppSheet (insp_id); items and logs get theirs (inspi_id, inspl_id).
 *  - status_code: AppSheet's status id (pitt, piv, clrd, cncld, ...), next to the readable status.
 *  - sheet_hash: fingerprint of the inspection's sheet rows, so an unchanged inspection is not rewritten each minute.
 *  - push_*: state of sending an inspection created or cancelled in EMS to AppSheet (null = came from AppSheet).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maintenance_inspections', function (Blueprint $table) {
            $table->string('appsheet_id', 32)->nullable()->unique()->after('id');
            $table->string('status_code', 20)->nullable()->index()->after('status');
            $table->unsignedBigInteger('equipment_id')->nullable()->index()->after('equipment_name');
            $table->foreignId('inspection_checklist_id')->nullable()->after('checklist_name')
                ->constrained('inspection_checklists')->nullOnDelete();
            $table->unsignedBigInteger('created_by')->nullable()->after('requested_at');
            $table->string('sheet_hash', 32)->nullable();
            $table->string('push_state', 10)->nullable()->index();
            $table->text('push_error')->nullable();
            $table->unsignedSmallInteger('push_attempts')->default(0);
            $table->timestamp('push_attempted_at')->nullable();
            $table->timestamp('appsheet_created_at')->nullable();
            $table->timestamp('appsheet_cancelled_at')->nullable();
        });

        Schema::table('maintenance_inspection_items', function (Blueprint $table) {
            $table->string('appsheet_id', 32)->nullable()->unique()->after('maintenance_inspection_id');
            $table->unsignedInteger('sort_order')->default(0);
        });

        Schema::table('maintenance_inspection_logs', function (Blueprint $table) {
            $table->string('appsheet_id', 32)->nullable()->unique()->after('maintenance_inspection_id');
        });
    }

    public function down(): void
    {
        Schema::table('maintenance_inspection_logs', function (Blueprint $table) {
            $table->dropUnique(['appsheet_id']);
            $table->dropColumn('appsheet_id');
        });

        Schema::table('maintenance_inspection_items', function (Blueprint $table) {
            $table->dropUnique(['appsheet_id']);
            $table->dropColumn(['appsheet_id', 'sort_order']);
        });

        Schema::table('maintenance_inspections', function (Blueprint $table) {
            $table->dropForeign(['inspection_checklist_id']);
            $table->dropUnique(['appsheet_id']);
            $table->dropIndex(['status_code']);
            $table->dropIndex(['equipment_id']);
            $table->dropIndex(['push_state']);
            $table->dropColumn([
                'appsheet_id', 'status_code', 'equipment_id', 'inspection_checklist_id', 'created_by', 'sheet_hash',
                'push_state', 'push_error', 'push_attempts', 'push_attempted_at', 'appsheet_created_at', 'appsheet_cancelled_at',
            ]);
        });
    }
};
