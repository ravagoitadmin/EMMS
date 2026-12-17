<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Status and action names, from the developer's wording to the user's: [id => [old title, new title]]. */
    private const STATUSES = [
        'pca' => ['Pending Completion Approval', 'Waiting for Manager Approval'],
        'rca' => ['Rejected Completion Approval', 'Returned to Technician'],
        'pndwor' => ['Pending WO Review', 'New Request - Waiting for Manager'],
    ];

    /** [id => [old present, old past, new present, new past]] */
    private const ACTIONS = [
        'reqcom' => ['Request Completion Approval', 'Requested Completion Approval', 'Submit Completed Work', 'Submitted Completed Work'],
    ];

    private const REMOVED_PERMISSION = 'CompleteWorkOrder:WorkOrderResource';

    /**
     * The technician's side of the paper form (what was found, the cause, the fix, parts, defective parts, failure
     * codes, time and remarks), the manager's work type and critical type, and who sent the work in for approval.
     */
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->string('wo_work_type', 2)->nullable();
            $table->string('wo_critical_type', 2)->nullable();
            $table->text('wo_problem_found')->nullable();
            $table->boolean('wo_parts_replaced')->nullable();
            $table->text('wo_parts_details')->nullable();
            $table->boolean('wo_defective_parts')->nullable();
            $table->string('wo_defective_returned_to')->nullable();
            $table->json('wo_failure_codes')->nullable();
            $table->dateTime('wo_work_started_at')->nullable();
            $table->dateTime('wo_work_ended_at')->nullable();
            $table->text('wo_completion_remarks')->nullable();
            $table->json('wo_completion_attachments')->nullable();
            $table->unsignedBigInteger('wo_completion_requested_by')->nullable();
            $table->dateTime('wo_completion_requested_dt')->nullable();
        });

        // A completion that was sent back is not closed; older rejections wrongly stamped a closed date.
        DB::table('work_orders')->where('wo_status_id', 'rca')->update(['wo_closed_dt' => null]);

        foreach (self::STATUSES as $id => [$old, $new]) {
            $this->renameStatus($id, $old, $new);
        }

        foreach (self::ACTIONS as $id => [$oldPresent, $oldPast, $newPresent, $newPast]) {
            DB::table('actions')->where('a_id', $id)->update(['a_present_tense' => $newPresent, 'a_past_tense' => $newPast]);
            DB::table('work_order_logs')->where('wol_a_id', $id)->update(['wol_a_log' => $newPast]);
        }

        // Managers no longer complete a work order themselves; the technician sends it in and the manager approves.
        if (Schema::hasTable('permissions') && Schema::hasTable('role_has_permissions')) {
            $permissionId = DB::table('permissions')->where('name', self::REMOVED_PERMISSION)->value('id');

            if ($permissionId !== null) {
                DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
                DB::table('model_has_permissions')->where('permission_id', $permissionId)->delete();
                DB::table('permissions')->where('id', $permissionId)->delete();
            }
        }
    }

    public function down(): void
    {
        foreach (self::STATUSES as $id => [$old, $new]) {
            $this->renameStatus($id, $new, $old);
        }

        foreach (self::ACTIONS as $id => [$oldPresent, $oldPast, $newPresent, $newPast]) {
            DB::table('actions')->where('a_id', $id)->update(['a_present_tense' => $oldPresent, 'a_past_tense' => $oldPast]);
            DB::table('work_order_logs')->where('wol_a_id', $id)->update(['wol_a_log' => $oldPast]);
        }

        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropColumn([
                'wo_work_type', 'wo_critical_type', 'wo_problem_found', 'wo_parts_replaced', 'wo_parts_details',
                'wo_defective_parts', 'wo_defective_returned_to', 'wo_failure_codes', 'wo_work_started_at',
                'wo_work_ended_at', 'wo_completion_remarks', 'wo_completion_attachments',
                'wo_completion_requested_by', 'wo_completion_requested_dt',
            ]);
        });
    }

    private function renameStatus(string $id, string $from, string $to): void
    {
        DB::table('statuses')->where('status_id', $id)->update(['status_title' => $to]);
        DB::table('work_order_logs')->where('wol_status_id', $id)->update(['wol_status_log' => $to]);
    }
};
