<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Equipment Arrival Report: what the operator reported when a unit came back to the yard, answered by each
     * maintenance department (a work order, or "not needed"). The lessee, yard and unit names are kept on the report
     * so it still reads right after they are renamed.
     */
    public function up(): void
    {
        Schema::create('arrival_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_id')->index();
            $table->unsignedBigInteger('asset_movement_id')->nullable()->unique();
            $table->date('report_date');
            $table->unsignedBigInteger('lessee_id')->nullable();
            $table->string('lessee_name')->nullable();
            $table->string('operator_name')->nullable();
            $table->dateTime('pulled_out_at')->nullable();
            $table->dateTime('arrived_at')->nullable();
            $table->unsignedBigInteger('yard_id')->nullable();
            $table->string('yard_name')->nullable();
            $table->text('problem_during_operation')->nullable();
            $table->text('problem_during_travel')->nullable();
            $table->text('damages')->nullable();
            $table->string('reported_by_name')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('created_by_name')->nullable();
            $table->timestamps();
        });

        Schema::create('arrival_report_responses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('arrival_report_id')->constrained('arrival_reports')->cascadeOnDelete();
            $table->unsignedBigInteger('department_id');
            $table->string('status', 20)->default('pending');
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('responded_by')->nullable();
            $table->string('responded_by_name')->nullable();
            $table->dateTime('responded_at')->nullable();
            $table->timestamps();

            $table->unique(['arrival_report_id', 'department_id']);
        });

        Schema::create('arrival_report_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('arrival_report_id')->constrained('arrival_reports')->cascadeOnDelete();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('event', 40);
            $table->text('message');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->dateTime('logged_at');
        });

        Schema::table('work_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('wo_arrival_report_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table): void {
            $table->dropColumn('wo_arrival_report_id');
        });

        Schema::dropIfExists('arrival_report_logs');
        Schema::dropIfExists('arrival_report_responses');
        Schema::dropIfExists('arrival_reports');
    }
};
