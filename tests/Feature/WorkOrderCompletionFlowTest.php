<?php

namespace Tests\Feature;

use App\Filament\Pages\WorkOrderReport;
use App\Filament\Resources\Departments\Pages\ViewDepartment;
use App\Filament\Resources\Equipment\Pages\ViewEquipment;
use App\Filament\Resources\Equipment\RelationManagers\WorkOrdersRelationManager;
use App\Filament\Resources\Equipment\Resources\WorkOrders\Pages\CreateWorkOrder as EquipmentCreateWorkOrder;
use App\Filament\Resources\Equipment\Resources\WorkOrders\Pages\ViewWorkOrder as EquipmentViewWorkOrder;
use App\Filament\Resources\Equipment\Resources\WorkOrders\RelationManagers\LogsRelationManager as EquipmentLogsRelationManager;
use App\Filament\Resources\Equipment\Resources\WorkOrders\RelationManagers\LogUpdatesRelationManager as EquipmentLogUpdatesRelationManager;
use App\Filament\Resources\Equipment\Resources\WorkOrders\RelationManagers\NotesRelationManager as EquipmentNotesRelationManager;
use App\Filament\Resources\Equipment\Resources\WorkOrders\WorkOrderResource as EquipmentWorkOrderResource;
use App\Filament\Resources\RequestorWorkOrders\Pages\ViewRequestorWorkOrder;
use App\Filament\Resources\TechnicianWorkOrders\Pages\ListTechnicianWorkOrders;
use App\Filament\Resources\TechnicianWorkOrders\Pages\ViewTechnicianWorkOrder;
use App\Filament\Resources\TechnicianWorkOrders\RelationManagers\LogsRelationManager as TechnicianLogsRelationManager;
use App\Filament\Resources\TechnicianWorkOrders\RelationManagers\LogUpdatesRelationManager as TechnicianLogUpdatesRelationManager;
use App\Filament\Resources\TechnicianWorkOrders\RelationManagers\ReportSubmissionsRelationManager as TechnicianReportSubmissionsRelationManager;
use App\Filament\Resources\TechnicianWorkOrders\TechnicianWorkOrderResource;
use App\Filament\Resources\WorkOrders\Pages\CreateWorkOrder;
use App\Filament\Resources\WorkOrders\Pages\ListWorkOrders;
use App\Filament\Resources\WorkOrders\Pages\ViewWorkOrder;
use App\Filament\Resources\WorkOrders\RelationManagers\ArrivalReportsRelationManager;
use App\Filament\Resources\WorkOrders\RelationManagers\InspectionsRelationManager;
use App\Filament\Resources\WorkOrders\RelationManagers\LogsRelationManager;
use App\Filament\Resources\WorkOrders\RelationManagers\LogUpdatesRelationManager;
use App\Filament\Resources\WorkOrders\RelationManagers\NotesRelationManager;
use App\Filament\Resources\WorkOrders\RelationManagers\ReportSubmissionsRelationManager;
use App\Filament\Resources\WorkOrders\WorkOrderResource;
use App\Filament\Resources\WorkOrderUpdates\Pages\ListWorkOrderUpdates;
use App\Filament\Resources\WorkOrderUpdates\Tables\WorkOrderUpdatesTable;
use App\Filament\Resources\WorkOrderUpdates\WorkOrderUpdateResource;
use App\Filament\Support\WorkOrderFields;
use App\Filament\Widgets\ApprovalsQueueWidget;
use App\Filament\Widgets\DashboardStatsOverview;
use App\Filament\Widgets\InspectionsWaitingWidget;
use App\Filament\Widgets\MyPendingWorkOrdersWidget;
use App\Mail\WorkOrderApprovalMail;
use App\Mail\WorkOrderAssignedMail;
use App\Models\AppUser;
use App\Models\AssetType;
use App\Models\Equipment;
use App\Models\ReportSubmission;
use App\Models\TechnicianWorkOrder;
use App\Models\WorkOrder;
use App\Models\WorkOrderLog;
use App\Models\WorkOrderLogUpdate;
use App\Services\WorkOrders\WorkOrderPrintForm;
use Carbon\CarbonInterface;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Wizard;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * One assigned technician submits the finished work, the manager approves it (completed) or sends it back to the
 * technicians (who fix it and submit again).
 */
class WorkOrderCompletionFlowTest extends TestCase
{
    private Equipment $equipment;

    private AppUser $manager;

    private AppUser $firstTechnician;

    private AppUser $secondTechnician;

    private AppUser $outsideTechnician;

    private WorkOrder $workOrder;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);
        Mail::fake();

        (require base_path('database/migrations/2026_04_24_054941_create_permission_tables.php'))->up();

        Schema::create('app_users', function (Blueprint $table): void {
            $table->id('user_id');
            $table->string('user_fname')->nullable();
            $table->string('user_lname')->nullable();
            $table->string('user_email')->nullable();
            $table->unsignedBigInteger('user_dep_id')->nullable();
            $table->boolean('is_active')->default(true);
        });

        Schema::create('departments', function (Blueprint $table): void {
            $table->id('dep_id');
            $table->string('dep_code')->nullable();
            $table->string('dep_name')->nullable();
        });

        Schema::create('asset_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 10)->unique();
            $table->string('name')->unique();
        });

        Schema::create('equipment_units', function (Blueprint $table): void {
            $table->id('eqm_id');
            $table->string('lifecycle_status_id')->nullable();
            $table->foreignId('asset_type_id')->nullable()->constrained('asset_types');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->unsignedBigInteger('eqm_eqmm_id')->nullable();
            $table->string('eqm_name');
            $table->string('eqm_prc_code')->nullable()->unique();
        });

        Schema::create('statuses', function (Blueprint $table): void {
            $table->string('status_id')->primary();
            $table->string('status_title');
            $table->string('status_color')->nullable();
            $table->string('status_icon')->nullable();
        });

        Schema::create('actions', function (Blueprint $table): void {
            $table->string('a_id')->primary();
            $table->string('a_name')->nullable();
            $table->string('a_past_tense')->nullable();
        });

        Schema::create('priorities', function (Blueprint $table): void {
            $table->id('prio_id');
            $table->string('prio_name');
        });

        // The inspections tab on the work order page counts the unit's inspections.
        Schema::create('maintenance_inspections', function (Blueprint $table): void {
            $table->id();
            $table->string('equipment_prc_code')->nullable();
            $table->string('department_code')->nullable();
        });

        Schema::create('work_orders', function (Blueprint $table): void {
            $table->id('wo_id');
            $table->string('wo_no');
            $table->unsignedBigInteger('wo_eqm_id');
            $table->unsignedBigInteger('wo_dep_id')->nullable();
            $table->unsignedBigInteger('wo_prio_id')->nullable();
            $table->unsignedBigInteger('wo_mt_id')->nullable();
            $table->string('wo_status_id')->nullable();
            $table->string('wo_title')->nullable();
            $table->text('wo_req_desc')->nullable();
            $table->text('wo_desc')->nullable();
            $table->timestamp('wo_requested_dt')->nullable();
            $table->json('wo_attachments')->nullable();
            $table->text('wo_root_cause')->nullable();
            $table->text('wo_corrective_action')->nullable();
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
            $table->json('wo_completion_corrections')->nullable();
            $table->json('wo_completion_draft')->nullable();
            $table->unsignedBigInteger('wo_completion_requested_by')->nullable();
            $table->dateTime('wo_completion_requested_dt')->nullable();
            $table->unsignedBigInteger('wo_created_by')->nullable();
            $table->timestamp('wo_created_dt')->nullable();
            $table->timestamp('wo_closed_dt')->nullable();
        });

        Schema::create('work_order_assignments', function (Blueprint $table): void {
            $table->unsignedBigInteger('woa_wo_id');
            $table->unsignedBigInteger('woa_worker_id');
        });

        Schema::create('work_order_logs', function (Blueprint $table): void {
            $table->id('wol_id');
            $table->unsignedBigInteger('wol_wo_id');
            $table->string('wol_a_id')->nullable();
            $table->string('wol_status_id')->nullable();
            $table->string('wol_a_log')->nullable();
            $table->string('wol_status_log')->nullable();
            $table->text('wol_note')->nullable();
            $table->unsignedBigInteger('wol_by')->nullable();
            $table->timestamp('wol_dt')->nullable();
        });

        Schema::create('work_order_log_updates', function (Blueprint $table): void {
            $table->id('wolu_id');
            $table->unsignedBigInteger('wolu_wo_id');
            $table->text('wolu_update_note');
            $table->text('wolu_attachments')->nullable();
            $table->unsignedBigInteger('wolu_by')->nullable();
            $table->timestamp('wolu_dt')->nullable();
            $table->string('wolu_source')->nullable();
            $table->string('wolu_gmail_message_id')->nullable()->unique();
            $table->string('wolu_gmail_thread_id')->nullable();
            $table->string('wolu_sender_email')->nullable();
            $table->string('wolu_reply_subject')->nullable();
            $table->string('wolu_reply_token')->nullable();
        });

        Schema::create('report_submissions', function (Blueprint $table): void {
            $table->id('rs_id');
            $table->unsignedBigInteger('rs_wo_id');
            $table->date('rs_work_date');
            $table->unsignedBigInteger('rs_submitted_by');
            $table->timestamp('rs_submitted_dt')->nullable();
        });

        Schema::create('worker_reports', function (Blueprint $table): void {
            $table->unsignedBigInteger('wr_rs_id');
            $table->unsignedBigInteger('wr_worker_id');
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        AssetType::flushIdCache();

        foreach ([
            'manager' => ['ViewAny:WorkOrderResource', 'View:WorkOrderResource', 'AddUpdate:WorkOrderResource', 'ApproveCompletion:WorkOrderResource', 'RejectCompletion:WorkOrderResource', 'CancelWorkOrder:WorkOrderResource', 'View:WorkOrderReport'],
            'technician' => ['ViewAny:TechnicianWorkOrderResource', 'View:TechnicianWorkOrderResource', 'AddUpdate:TechnicianWorkOrderResource', 'AddReport:TechnicianWorkOrderResource', 'RequestCompletion:TechnicianWorkOrderResource'],
        ] as $roleName => $permissions) {
            $role = Role::create(['name' => $roleName, 'guard_name' => 'web']);

            foreach ($permissions as $permission) {
                $role->givePermissionTo(Permission::create(['name' => $permission, 'guard_name' => 'web']));
            }
        }

        DB::table('departments')->insert(['dep_id' => 1, 'dep_code' => 'MECH', 'dep_name' => 'Mechanical']);
        DB::table('statuses')->insert([
            ['status_id' => 'inprog', 'status_title' => 'In Progress', 'status_color' => 'info'],
            ['status_id' => 'pca', 'status_title' => 'Waiting for Manager Approval', 'status_color' => 'warning'],
            ['status_id' => 'rca', 'status_title' => 'Returned to Technician', 'status_color' => 'danger'],
            ['status_id' => 'cmp', 'status_title' => 'Completed', 'status_color' => 'success'],
        ]);
        DB::table('actions')->insert([
            ['a_id' => 'reqcom', 'a_name' => 'Submit Completed Work', 'a_past_tense' => 'Submitted Completed Work'],
            ['a_id' => 'approve', 'a_name' => 'Approve', 'a_past_tense' => 'Approved'],
            ['a_id' => 'reject', 'a_name' => 'Reject', 'a_past_tense' => 'Rejected'],
        ]);

        $this->equipment = Equipment::factory()->equipment()->create(['eqm_name' => 'Forklift 3']);
        $this->manager = $this->user('Mara', 'manager@example.com', 'manager');
        $this->firstTechnician = $this->user('Tomas', 'tomas@example.com', 'technician');
        $this->secondTechnician = $this->user('Tina', 'tina@example.com', 'technician');
        $this->outsideTechnician = $this->user('Olga', 'olga@example.com', 'technician');

        $this->workOrder = WorkOrder::query()->forceCreate([
            'wo_no' => 'WOM261204001',
            'wo_eqm_id' => $this->equipment->eqm_id,
            'wo_dep_id' => 1,
            'wo_status_id' => 'inprog',
            'wo_desc' => 'Leaking hydraulic hose',
            'wo_created_by' => $this->manager->user_id,
            'wo_created_dt' => now(),
        ]);
        $this->workOrder->workers()->sync([$this->firstTechnician->user_id, $this->secondTechnician->user_id]);

        Filament::setCurrentPanel('admin');
    }

    private function user(string $firstName, string $email, string $role): AppUser
    {
        $user = AppUser::create(['user_fname' => $firstName, 'user_lname' => 'Cruz', 'user_email' => $email, 'user_dep_id' => 1, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function completionAnswers(array $overrides = []): array
    {
        return [
            'wo_problem_found' => 'Hose cracked near the fitting',
            'wo_root_cause' => 'Worn hose',
            'wo_corrective_action' => 'Replaced the hose',
            'wo_parts_replaced' => 1,
            'wo_parts_details' => 'Hose 1/2 inch, part no. H-120',
            'wo_defective_parts' => 1,
            'wo_defective_returned_to' => 'Warehouse',
            'wo_failure_codes' => ['ARLK', 'BRNG'],
            'wo_work_started_at' => '2026-12-17 08:00:00',
            'wo_work_ended_at' => '2026-12-17 10:30:00',
            'wo_completion_remarks' => 'Tested for 10 minutes, no leak',
            ...$overrides,
        ];
    }

    public function test_a_technician_previews_the_report_of_a_completed_work_order_with_nothing_to_download(): void
    {
        $this->allowReportPreview();
        $this->completeTheWorkOrder();

        $this->technicianPage($this->firstTechnician)
            ->assertActionVisible('previewReport')
            ->mountAction('previewReport')
            ->assertMountedActionModalSeeHtml('<iframe')
            ->assertMountedActionModalSee(['WOM261204001', 'Replaced the hose', 'Isara'])
            ->assertMountedActionModalDontSee(['this.print', '.pdf', route('work-orders.print', $this->workOrder)]);
    }

    public function test_the_report_preview_can_be_switched_off_in_the_role_permissions(): void
    {
        $this->allowReportPreview();
        $this->completeTheWorkOrder();
        Role::findByName('technician')->revokePermissionTo('PreviewReport:TechnicianWorkOrderResource');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->technicianPage($this->firstTechnician)->assertActionHidden('previewReport');
        $this->assertContains('previewReport', config('filament-shield.resources.manage.'.TechnicianWorkOrderResource::class));
    }

    public function test_there_is_no_report_to_preview_before_the_work_order_is_completed(): void
    {
        $this->allowReportPreview();

        $this->technicianPage($this->firstTechnician)->assertActionHidden('previewReport');
    }

    /** Runs the migration that creates the permission and gives it to technicians. */
    private function allowReportPreview(): void
    {
        (require base_path('database/migrations/2026_12_23_110000_add_technician_report_preview_permission.php'))->up();
    }

    private function completeTheWorkOrder(): void
    {
        $this->workOrder->forceFill(['wo_status_id' => 'cmp', 'wo_corrective_action' => 'Replaced the hose', 'wo_closed_dt' => now()])->save();
    }

    private function technicianPage(AppUser $technician): Testable
    {
        $this->actingAs($technician);

        return Livewire::test(ViewTechnicianWorkOrder::class, ['record' => $this->workOrder->wo_id]);
    }

    private function managerPage(): Testable
    {
        $this->actingAs($this->manager);

        return Livewire::test(ViewWorkOrder::class, ['record' => $this->workOrder->wo_id]);
    }

    private function assertPageWasOutOfDate(): void
    {
        $this->assertTrue(
            collect(session('filament.notifications'))->contains(fn (array $notification): bool => $notification['title'] === 'This page was out of date'),
            'The out-of-date page was not warned.',
        );
    }

    private function submitAsFirstTechnician(): void
    {
        $this->technicianPage($this->firstTechnician)
            ->callAction('requestCompletion', $this->completionAnswers())
            ->assertHasNoFormErrors();
    }

    public function test_an_assigned_technician_submits_the_completed_work_for_approval(): void
    {
        $this->technicianPage($this->firstTechnician)
            ->callAction('requestCompletion', $this->completionAnswers())
            ->assertHasNoFormErrors()
            ->assertNotified('Sent to the manager for approval.');

        $workOrder = $this->workOrder->fresh();
        $this->assertSame('pca', $workOrder->wo_status_id);
        $this->assertSame('Hose cracked near the fitting', $workOrder->wo_problem_found);
        $this->assertSame('Worn hose', $workOrder->wo_root_cause);
        $this->assertSame('Replaced the hose', $workOrder->wo_corrective_action);
        $this->assertTrue($workOrder->wo_parts_replaced);
        $this->assertSame('Hose 1/2 inch, part no. H-120', $workOrder->wo_parts_details);
        $this->assertTrue($workOrder->wo_defective_parts);
        $this->assertSame('Warehouse', $workOrder->wo_defective_returned_to);
        $this->assertSame(['ARLK', 'BRNG'], $workOrder->wo_failure_codes);
        $this->assertSame('Tested for 10 minutes, no leak', $workOrder->wo_completion_remarks);
        $this->assertSame($this->firstTechnician->user_id, $workOrder->wo_completion_requested_by);
        $this->assertNotNull($workOrder->wo_completion_requested_dt);
        $this->assertNull($workOrder->wo_closed_dt);

        $log = DB::table('work_order_logs')->sole();
        $this->assertSame('reqcom', $log->wol_a_id);
        $this->assertSame('pca', $log->wol_status_id);
        $this->assertSame('Tested for 10 minutes, no leak', $log->wol_note);
    }

    public function test_a_technician_saves_a_half_filled_form_as_a_draft_and_continues_it_later(): void
    {
        Storage::fake('local');
        $photo = UploadedFile::fake()->image('repaired.jpg');

        $this->technicianPage($this->firstTechnician)
            ->mountAction('requestCompletion')
            ->fillForm([
                'wo_problem_found' => 'Hose cracked near the fitting',
                'wo_parts_replaced' => 1,
                'wo_work_started_at' => '2026-12-17 08:00:00',
                'wo_completion_attachments' => [$photo],
            ])
            ->callAction('saveCompletionDraft')
            ->assertHasNoFormErrors();

        $workOrder = $this->workOrder->fresh();
        $this->assertSame('inprog', $workOrder->wo_status_id, 'A draft is not sent to the manager.');
        $this->assertNull($workOrder->wo_problem_found, 'A draft does not show on the work order or its report.');
        $this->assertSame('Hose cracked near the fitting', $workOrder->wo_completion_draft['wo_problem_found']);
        $photos = $workOrder->wo_completion_draft['wo_completion_attachments'];
        $this->assertCount(1, $photos);
        Storage::disk('local')->assertExists($photos[0]);
        Mail::assertNothingQueued();

        $this->technicianPage($this->secondTechnician)
            ->mountAction('requestCompletion')
            ->assertSchemaStateSet([
                'wo_problem_found' => 'Hose cracked near the fitting',
                'wo_parts_replaced' => 1,
            ])
            ->fillForm(array_diff_key($this->completionAnswers(), ['wo_problem_found' => true, 'wo_work_started_at' => true]))
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $workOrder = $this->workOrder->fresh();
        $this->assertSame('pca', $workOrder->wo_status_id);
        $this->assertSame('Hose cracked near the fitting', $workOrder->wo_problem_found);
        $this->assertSame('2026-12-17 08:00:00', $workOrder->wo_work_started_at->format('Y-m-d H:i:s'));
        $this->assertSame($photos, $workOrder->wo_completion_attachments, 'The photo saved with the draft is sent in.');
        $this->assertNull($workOrder->wo_completion_draft);
    }

    public function test_a_draft_takes_only_photos(): void
    {
        Storage::fake('local');

        $this->technicianPage($this->firstTechnician)
            ->mountAction('requestCompletion')
            ->fillForm(['wo_completion_attachments' => [UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')]])
            ->callAction('saveCompletionDraft');

        $this->assertNull($this->workOrder->fresh()->wo_completion_draft);
    }

    public function test_the_manager_reads_every_update_of_the_department_on_one_page(): void
    {
        $this->allowWorkOrderUpdates();
        $comment = 'Ordered a new hose from the supplier and it should arrive by the end of this week';
        $mine = $this->progressUpdate($this->workOrder, $comment);
        $elsewhere = $this->otherWorkOrder('inprog', $this->firstTechnician);
        $elsewhere->forceFill(['wo_dep_id' => 2])->save();
        $other = $this->progressUpdate($elsewhere, 'Another department');
        $this->actingAs($this->manager);

        $this->assertTrue(WorkOrderUpdateResource::canViewAny());

        Livewire::test(ListWorkOrderUpdates::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$other])
            ->assertTableColumnStateSet('workOrder.wo_no', 'WOM261204001', $mine)
            ->assertTableColumnStateSet('equipment', $this->equipment->assetCodeAndName(), $mine)
            ->assertTableColumnStateSet('technicians', ['Tomas Cruz', 'Tina Cruz'], $mine)
            ->assertTableColumnStateSet('location', 'Main Yard', $mine)
            ->assertTableColumnFormattedStateSet('wolu_update_note', Str::limit($comment, 60), $mine);
    }

    public function test_the_updates_can_be_filtered_by_equipment_and_grouped_by_work_order_status(): void
    {
        $this->allowWorkOrderUpdates();
        $inProgress = $this->progressUpdate($this->workOrder, 'Still working');
        $done = $this->otherWorkOrder('cmp', $this->firstTechnician);
        $loader = Equipment::factory()->equipment()->create(['eqm_name' => 'Wheel Loader', 'eqm_prc_code' => 'WL#1']);
        $done->forceFill(['wo_eqm_id' => $loader->eqm_id])->save();
        $finished = $this->progressUpdate($done, 'All done');
        $this->actingAs($this->manager);

        $this->assertSame('WL#1 - Wheel Loader', WorkOrderUpdatesTable::equipmentOptions()[$loader->eqm_id]);

        Livewire::test(ListWorkOrderUpdates::class)
            ->filterTable('equipment', $loader->eqm_id)
            ->assertCanSeeTableRecords([$finished])
            ->assertCanNotSeeTableRecords([$inProgress]);

        Livewire::test(ListWorkOrderUpdates::class)
            ->set('activeTab', 'completed')
            ->assertCanSeeTableRecords([$finished])
            ->assertCanNotSeeTableRecords([$inProgress])
            ->set('activeTab', 'in_progress')
            ->assertCanSeeTableRecords([$inProgress])
            ->assertCanNotSeeTableRecords([$finished]);
    }

    public function test_the_updates_page_is_only_for_those_given_the_permission(): void
    {
        $this->allowWorkOrderUpdates();

        Role::findByName('technician')->revokePermissionTo('ViewAny:WorkOrderUpdateResource');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->firstTechnician->fresh());
        $this->assertFalse(WorkOrderUpdateResource::canViewAny());
        Livewire::test(ListWorkOrderUpdates::class)->assertForbidden();

        Role::findByName('manager')->revokePermissionTo('ViewAny:WorkOrderUpdateResource');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->manager->fresh());
        $this->assertFalse(WorkOrderUpdateResource::canViewAny());
    }

    public function test_opening_a_row_shows_the_update_itself_not_the_work_order(): void
    {
        $this->allowWorkOrderUpdates();
        $comment = 'Ordered a new hose from the supplier and it should arrive by the end of this week';
        $update = $this->progressUpdate($this->workOrder, $comment);
        $this->actingAs($this->manager);

        $page = Livewire::test(ListWorkOrderUpdates::class);

        $this->assertNull($page->instance()->getTable()->getRecordUrl($update));
        $this->assertSame('view', $page->instance()->getTable()->getRecordAction($update));

        $page->mountAction(TestAction::make('view')->table($update))
            ->assertMountedActionModalSee([
                $comment,
                'WOM261204001',
                $this->equipment->assetCodeAndName(),
                'Tomas Cruz',
                'Tina Cruz',
                'Main Yard',
                'Added by',
            ]);
    }

    public function test_an_update_is_opened_only_with_the_view_permission(): void
    {
        $this->allowWorkOrderUpdates();
        $update = $this->progressUpdate($this->workOrder, 'Still working');
        Role::findByName('manager')->revokePermissionTo('View:WorkOrderUpdateResource');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->manager->fresh());

        Livewire::test(ListWorkOrderUpdates::class)
            ->assertCanSeeTableRecords([$update])
            ->assertActionHidden(TestAction::make('view')->table($update));
    }

    public function test_a_technician_reads_the_updates_of_their_own_work_orders_in_tagalog(): void
    {
        $this->allowWorkOrderUpdates();
        $comment = 'Ordered a new hose from the supplier';
        $mine = $this->progressUpdate($this->workOrder, $comment);
        $elsewhere = $this->otherWorkOrder('cmp', $this->outsideTechnician);
        $loader = Equipment::factory()->equipment()->create(['eqm_name' => 'Wheel Loader', 'eqm_prc_code' => 'WL#1']);
        $elsewhere->forceFill(['wo_eqm_id' => $loader->eqm_id])->save();
        $notMine = $this->progressUpdate($elsewhere, 'Work of someone else');
        $this->actingAs($this->firstTechnician);

        $this->assertTrue(WorkOrderUpdateResource::canViewAny());
        $this->assertArrayNotHasKey($loader->eqm_id, WorkOrderUpdatesTable::equipmentOptions());

        Livewire::test(ListWorkOrderUpdates::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$notMine])
            ->assertSee(['Mga Update sa Trabaho', 'Ano ang nagawa', 'Petsa at Oras', 'Ginagawa Pa'])
            ->assertDontSee(['Update Comment', 'Pending Completion Approval'])
            ->mountAction(TestAction::make('view')->table($mine))
            ->assertMountedActionModalSee([$comment, 'Update sa Trabaho', 'Sino ang nagdagdag', 'Isara'])
            ->assertMountedActionModalSeeHtml(TechnicianWorkOrderResource::getUrl('view', ['record' => $this->workOrder->wo_id]));
    }

    public function test_the_technicians_update_and_history_pop_ups_close_in_tagalog(): void
    {
        DB::table('statuses')->update(['status_icon' => 'heroicon-o-clock']);
        $update = $this->progressUpdate($this->workOrder, 'Still working');
        $this->submitAsFirstTechnician();
        $log = WorkOrderLog::query()->where('wol_wo_id', $this->workOrder->wo_id)->firstOrFail();
        $this->actingAs($this->firstTechnician);
        $onPage = ['ownerRecord' => TechnicianWorkOrder::query()->findOrFail($this->workOrder->wo_id), 'pageClass' => ViewTechnicianWorkOrder::class];

        foreach ([[TechnicianLogUpdatesRelationManager::class, $update], [TechnicianLogsRelationManager::class, $log]] as [$manager, $record]) {
            Livewire::test($manager, $onPage)
                ->mountAction(TestAction::make('view')->table($record))
                ->assertMountedActionModalSee('Isara');
        }
    }

    public function test_the_technicians_work_orders_are_grouped_in_tabs_by_status(): void
    {
        // The status filter sorts its choices with MySQL's FIELD(), which SQLite does not have.
        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', fn ($value, ...$list): int => (int) array_search($value, $list, false) + 1);
        $this->allowWorkOrderUpdates();
        $inProgress = TechnicianWorkOrder::query()->findOrFail($this->workOrder->wo_id);
        $done = TechnicianWorkOrder::query()->findOrFail($this->otherWorkOrder('cmp', $this->firstTechnician)->wo_id);
        $sentBack = TechnicianWorkOrder::query()->findOrFail($this->otherWorkOrder('rca', $this->firstTechnician)->wo_id);
        $this->otherWorkOrder('cmp', $this->outsideTechnician);
        $waiting = TechnicianWorkOrder::query()->findOrFail($this->otherWorkOrder('pndwor', $this->firstTechnician)->wo_id);
        $rejected = TechnicianWorkOrder::query()->findOrFail($this->otherWorkOrder('rej', $this->firstTechnician)->wo_id);
        $this->actingAs($this->firstTechnician);

        $page = Livewire::test(ListTechnicianWorkOrders::class);
        $tabs = $page->instance()->getTabs();

        $this->assertSame(['all', 'inprog', 'rca', 'pca', 'cmp', 'cnc'], array_keys($tabs));
        $this->assertSame(
            ['Lahat', 'Ginagawa Pa', 'Ibinalik para Ayusin', 'Naghihintay ng Approval', 'Tapos Na', 'Kinansela'],
            array_values(array_map(fn (Tab $tab): string => $tab->getLabel(), $tabs))
        );
        $this->assertSame(3, (int) $tabs['all']->getBadge());
        $this->assertSame(1, (int) $tabs['cmp']->getBadge());

        $this->assertSame(
            ['in_progress', 'sent_back', 'for_approval', 'completed', 'cancelled'],
            array_slice(array_keys(Livewire::test(ListWorkOrderUpdates::class)->instance()->getTabs()), 1)
        );

        $page->assertCanNotSeeTableRecords([$waiting, $rejected])
            ->assertCanSeeTableRecords([$inProgress, $done, $sentBack])
            ->set('activeTab', 'cmp')
            ->assertCanSeeTableRecords([$done])
            ->assertCanNotSeeTableRecords([$inProgress, $sentBack])
            ->set('activeTab', 'rca')
            ->assertCanSeeTableRecords([$sentBack])
            ->assertCanNotSeeTableRecords([$inProgress, $done]);
    }

    /** The permissions as the migration hands them out, and the table an equipment's location is read from. */
    private function allowWorkOrderUpdates(): void
    {
        Schema::create('locations', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('parent_id')->nullable();
        });
        Schema::table('equipment_units', fn (Blueprint $table) => $table->unsignedBigInteger('location_id')->nullable());
        DB::table('locations')->insert(['id' => 1, 'name' => 'Main Yard']);
        DB::table('equipment_units')->where('eqm_id', $this->equipment->eqm_id)->update(['location_id' => 1]);
        Role::findByName('manager')->givePermissionTo(Permission::findOrCreate('ViewLocation:EquipmentResource', 'web'));

        (require base_path('database/migrations/2026_12_29_100000_add_work_order_update_permissions.php'))->up();
        (require base_path('database/migrations/2026_12_29_110000_give_technicians_work_order_updates.php'))->up();
    }

    private function progressUpdate(WorkOrder $workOrder, string $note): WorkOrderLogUpdate
    {
        return WorkOrderLogUpdate::query()->create([
            'wolu_wo_id' => $workOrder->wo_id,
            'wolu_update_note' => $note,
            'wolu_by' => $this->firstTechnician->user_id,
            'wolu_dt' => now(),
        ]);
    }

    public function test_work_orders_are_found_by_number_equipment_technician_or_what_was_written(): void
    {
        $this->workOrder->forceFill(['wo_title' => 'Hydraulic leak'])->save();
        $this->equipment->forceFill(['eqm_prc_code' => 'FL#3'])->saveQuietly();
        $this->progressUpdate($this->workOrder, 'Ordered a new seal kit');
        Schema::create('work_order_notes', function (Blueprint $table): void {
            $table->id('won_id');
            $table->unsignedBigInteger('won_wo_id');
            $table->text('won_note');
        });
        $this->actingAs($this->manager);

        foreach (['WOM261204001', 'FL#3', 'Forklift 3', 'Hydraulic', 'Tomas', 'seal kit', 'Forklift Tina'] as $term) {
            $results = WorkOrderResource::getGlobalSearchResults($term);

            $this->assertCount(1, $results, $term);
            $this->assertSame('WOM261204001 — Hydraulic leak', (string) $results->first()->title);
        }

        $details = WorkOrderResource::getGlobalSearchResults('FL#3')->first()->details;
        $this->assertSame('FL#3 - Forklift 3', $details['Equipment']);
        $this->assertSame('In Progress', $details['Status']);
        $this->assertSame('Tomas Cruz, Tina Cruz', $details['Technicians']);

        $this->assertFalse(TechnicianWorkOrderResource::canGloballySearch(), 'The same work order is not listed twice.');
    }

    public function test_a_technician_finds_only_their_own_work_orders_by_equipment(): void
    {
        $this->equipment->forceFill(['eqm_prc_code' => 'FL#3'])->saveQuietly();

        $this->actingAs($this->firstTechnician);
        $this->assertTrue(TechnicianWorkOrderResource::canGloballySearch());
        $this->assertCount(1, TechnicianWorkOrderResource::getGlobalSearchResults('FL#3'));

        $this->actingAs($this->outsideTechnician);
        $this->assertCount(0, TechnicianWorkOrderResource::getGlobalSearchResults('FL#3'));
    }

    public function test_the_technician_reads_the_work_order_in_tagalog(): void
    {
        $this->technicianPage($this->firstTechnician)
            ->assertSee(['Mga Gagawin', 'I-submit ang Natapos na Trabaho', 'Magdagdag ng Update', 'Magdagdag ng Daily Report', 'Ginagawa Pa'])
            ->assertDontSee(['Submit Completed Work', 'Add Progress Update', 'Add Daily Work Report']);

        $this->submitAsFirstTechnician();

        $this->technicianPage($this->firstTechnician)
            ->assertSee([
                'Detalye ng Work Order',
                'Mga Naka-assign na Technician',
                'Naghihintay ng Approval',
                'Detalye ng Natapos na Trabaho',
                'Ano ang nakitang sira',
                'Dahilan ng pagkasira',
                'Oras ng Trabaho',
                'Komento',
                'Mga Update',
                'Kasaysayan',
            ])
            ->assertDontSee(['Work Order Details', 'Completion Details', 'Assigned Technicians', 'History Log', 'Waiting for Manager Approval']);

        // The history badges draw each status's icon.
        DB::table('statuses')->update(['status_icon' => 'heroicon-o-clock']);

        Livewire::test(TechnicianLogsRelationManager::class, ['ownerRecord' => TechnicianWorkOrder::query()->findOrFail($this->workOrder->wo_id), 'pageClass' => ViewTechnicianWorkOrder::class])
            ->assertSee(['Huling Ginawa', 'Ipinasa ang natapos na trabaho', 'Petsa at Oras'])
            ->assertDontSee('Submitted Completed Work');

        $this->managerPage()
            ->assertSee(['Work Order Details', 'Completion Details', 'History Log'])
            ->assertDontSee('Detalye ng Work Order');
    }

    public function test_details_that_do_not_apply_are_cleared(): void
    {
        $this->technicianPage($this->firstTechnician)
            ->callAction('requestCompletion', $this->completionAnswers([
                'wo_parts_replaced' => 0,
                'wo_parts_details' => 'left over text',
                'wo_defective_parts' => 0,
                'wo_defective_returned_to' => 'left over text',
            ]))
            ->assertHasNoFormErrors();

        $workOrder = $this->workOrder->fresh();
        $this->assertFalse($workOrder->wo_parts_replaced);
        $this->assertNull($workOrder->wo_parts_details);
        $this->assertFalse($workOrder->wo_defective_parts);
        $this->assertNull($workOrder->wo_defective_returned_to);
    }

    public function test_the_completion_form_asks_for_every_required_answer(): void
    {
        $this->technicianPage($this->firstTechnician)
            ->callAction('requestCompletion', $this->completionAnswers([
                'wo_problem_found' => '',
                'wo_root_cause' => '',
                'wo_corrective_action' => '',
                'wo_failure_codes' => [],
                'wo_work_started_at' => null,
                'wo_work_ended_at' => null,
            ]))
            ->assertHasFormErrors([
                'wo_problem_found' => 'required',
                'wo_root_cause' => 'required',
                'wo_corrective_action' => 'required',
                'wo_failure_codes' => 'required',
                'wo_work_started_at' => 'required',
                'wo_work_ended_at' => 'required',
            ]);

        $this->assertSame('inprog', $this->workOrder->fresh()->wo_status_id);
    }

    public function test_the_technicians_submit_form_is_in_tagalog(): void
    {
        $this->technicianPage($this->firstTechnician)
            ->mountAction('requestCompletion')
            ->assertMountedActionModalSee([
                'I-submit ang Natapos na Trabaho',
                'Ipadala para Aprubahan',
                'Kanselahin',
                'Ano ang nakita mong sira?',
                'Ano ang dahilan ng pagkasira?',
                'Ano ang ginawa mo para maayos ito?',
                'May pinalitan bang parts?',
                'Walang pinalitan',
                'May sirang parts ba?',
                'Kailan nagsimula ang trabaho?',
                'Kailan natapos ang trabaho?',
                'Komento',
                'I-save muna (Draft)',
                'Mga Photo ng Natapos na Trabaho',
            ]);

        $this->technicianPage($this->firstTechnician)
            ->callAction('requestCompletion', $this->completionAnswers(['wo_problem_found' => '']))
            ->assertHasFormErrors(['wo_problem_found' => 'required'])
            ->assertMountedActionModalSee('Kailangan itong sagutan.');
    }

    public function test_the_technicians_update_and_daily_report_forms_are_in_tagalog(): void
    {
        $this->technicianPage($this->firstTechnician)
            ->mountAction('addUpdate')
            ->assertMountedActionModalSee([
                'Magdagdag ng Update sa Trabaho',
                'Ano na ang nagawa?',
                'Mga Photo',
                'Ipadala',
                'Kanselahin',
            ]);

        $this->technicianPage($this->firstTechnician)
            ->callAction('addUpdate', ['wolu_update_note' => ''])
            ->assertHasFormErrors(['wolu_update_note' => 'required'])
            ->assertMountedActionModalSee('Kailangan itong sagutan.');

        $this->technicianPage($this->firstTechnician)
            ->mountAction('addReport')
            ->assertMountedActionModalSee([
                'Magdagdag ng Daily Work Report',
                'Petsa ng Trabaho',
                'Mga naka-assign na technician',
                'Ipadala',
                'Kanselahin',
            ]);

        $this->technicianPage($this->firstTechnician)
            ->callAction('addReport', ['rs_work_date' => today()->addDay()->toDateString(), 'rs_worker_ids' => []])
            ->assertHasFormErrors(['rs_work_date', 'rs_worker_ids' => 'required'])
            ->assertMountedActionModalSee(['Hindi puwedeng lampas sa araw na ito.', 'Kailangan itong sagutan.']);
    }

    public function test_parts_details_and_the_returned_to_place_are_required_when_they_apply(): void
    {
        $this->technicianPage($this->firstTechnician)
            ->callAction('requestCompletion', $this->completionAnswers([
                'wo_parts_details' => '',
                'wo_defective_returned_to' => '',
            ]))
            ->assertHasFormErrors(['wo_parts_details' => 'required', 'wo_defective_returned_to' => 'required']);

        $this->assertSame('inprog', $this->workOrder->fresh()->wo_status_id);
    }

    public function test_no_more_than_four_failure_codes_can_be_picked(): void
    {
        $this->technicianPage($this->firstTechnician)
            ->callAction('requestCompletion', $this->completionAnswers([
                'wo_failure_codes' => ['ARLK', 'ALRM', 'BRNG', 'CALB', 'DIRT'],
            ]))
            ->assertHasFormErrors(['wo_failure_codes']);

        $this->assertSame('inprog', $this->workOrder->fresh()->wo_status_id);
    }

    public function test_the_failure_codes_are_limited_to_the_work_orders_department(): void
    {
        $this->technicianPage($this->firstTechnician)
            ->callAction('requestCompletion', $this->completionAnswers(['wo_failure_codes' => ['ARLK', 'SHRT']]))
            ->assertHasFormErrors(['wo_failure_codes.1']);

        $this->assertSame('inprog', $this->workOrder->fresh()->wo_status_id);
    }

    public function test_each_department_only_sees_its_own_work_types_and_failure_codes(): void
    {
        DB::table('departments')->insert([
            ['dep_id' => 2, 'dep_code' => 'ELEC', 'dep_name' => 'Electrical'],
            ['dep_id' => 3, 'dep_code' => 'PREV', 'dep_name' => 'Preventive'],
            ['dep_id' => 4, 'dep_code' => 'OPS', 'dep_name' => 'Operations'],
        ]);

        // Welding (3) belongs to the preventive department only.
        $this->assertSame([1], array_keys(WorkOrderFields::workTypeOptions(1)));
        $this->assertSame([2], array_keys(WorkOrderFields::workTypeOptions(2)));
        $this->assertSame([3, 4, 5, 6, 7, 8, 9], array_keys(WorkOrderFields::workTypeOptions(3)));
        $this->assertCount(9, WorkOrderFields::workTypeOptions(4), 'A department with no rules sees every work type.');
        $this->assertCount(9, WorkOrderFields::workTypeOptions(null));

        $this->assertContains('BRNG - Bearing Problem', WorkOrderFields::failureCodeOptions(1));
        $this->assertNotContains('SHRT - Short Circuit', WorkOrderFields::failureCodeOptions(1));
        $this->assertContains('SHRT - Short Circuit', WorkOrderFields::failureCodeOptions(2));
        $this->assertNotContains('BRNG - Bearing Problem', WorkOrderFields::failureCodeOptions(2));
        $this->assertContains('LLUB - Lack of Lubrication', WorkOrderFields::failureCodeOptions(3));
        $this->assertCount(19, WorkOrderFields::failureCodeOptions(4));
    }

    public function test_every_listed_code_in_the_department_rules_really_exists(): void
    {
        foreach (config('work_orders.departments') as $rules) {
            $this->assertSame([], array_diff($rules['work_types'], array_keys(config('work_orders.work_types'))));
            $this->assertSame([], array_diff($rules['failure_codes'], array_keys(config('work_orders.failure_codes'))));
        }
    }

    public function test_codes_already_saved_on_the_work_order_stay_selectable_after_it_is_returned(): void
    {
        $this->assertArrayHasKey('SHRT', WorkOrderFields::failureCodeOptions(1, ['SHRT']));
        $this->assertArrayNotHasKey('SHRT', WorkOrderFields::failureCodeOptions(1));
    }

    public function test_mechanical_and_electrical_work_orders_start_with_their_own_type_of_work(): void
    {
        DB::table('departments')->insert([
            ['dep_id' => 2, 'dep_code' => 'ELEC', 'dep_name' => 'Electrical'],
            ['dep_id' => 3, 'dep_code' => 'PREV', 'dep_name' => 'Preventive'],
        ]);

        $this->assertSame('1', WorkOrderFields::defaultWorkType(1));
        $this->assertSame('2', WorkOrderFields::defaultWorkType(2));
        $this->assertNull(WorkOrderFields::defaultWorkType(3), 'Preventive has seven types, so nothing is chosen for them.');
        $this->assertNull(WorkOrderFields::defaultWorkType(null));
    }

    public function test_a_mechanical_manager_opens_the_create_form_with_mechanical_already_chosen(): void
    {
        Role::findByName('manager')->givePermissionTo(Permission::create(['name' => 'Create:WorkOrderResource', 'guard_name' => 'web']));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->manager);

        $component = Livewire::test(CreateWorkOrder::class);

        $this->assertEquals('1', $component->get('data.wo_work_type'));
    }

    public function test_the_type_of_work_choices_follow_the_department_of_the_work_order(): void
    {
        $workType = WorkOrderFields::typeFields(fn (): ?int => 1)[0];

        $this->assertSame([1], array_keys($workType->getOptions()));
    }

    public function test_the_manager_creates_a_work_order_on_one_form_without_a_next_step(): void
    {
        Role::findByName('manager')->givePermissionTo(Permission::create(['name' => 'Create:WorkOrderResource', 'guard_name' => 'web']));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->manager);

        $page = Livewire::test(CreateWorkOrder::class)
            ->assertFormFieldExists('wo_desc')
            ->assertFormFieldExists('wo_work_type')
            ->assertFormFieldExists('worker_ids');

        $wizards = collect($page->instance()->getSchema('form')->getFlatComponents())
            ->filter(fn ($component): bool => $component instanceof Wizard);

        $this->assertCount(0, $wizards);

        $sections = collect($page->instance()->getSchema('form')->getFlatComponents())
            ->filter(fn ($component): bool => $component instanceof Section)
            ->map(fn (Section $section) => $section->getHeading())
            ->values()
            ->all();

        $this->assertSame(['Work Order'], $sections);

        $names = collect($page->instance()->getSchema('form')->getFlatComponents())
            ->map(fn ($component) => method_exists($component, 'getName') ? $component->getName() : null)
            ->filter()
            ->values()
            ->all();

        $this->assertLessThan(array_search('wo_attachments', $names, true), array_search('worker_ids', $names, true), 'Assigned Technicians come before Photos or Files.');

        $page->assertSee('Up to 10 files, 5 MB each.');

        $upload = collect($page->instance()->getSchema('form')->getFlatComponents())
            ->first(fn ($component): bool => method_exists($component, 'getName') && $component->getName() === 'wo_attachments');
        $this->assertSame(5120, $upload->getMaxSize());
    }

    public function test_the_assigned_technicians_get_the_action_required_email_when_the_work_order_is_created(): void
    {
        Mail::fake();
        DB::table('actions')->insert(['a_id' => 'create', 'a_name' => 'Create', 'a_past_tense' => 'Created']);
        DB::table('priorities')->insert(['prio_id' => 1, 'prio_name' => 'High']);
        Role::findByName('manager')->givePermissionTo(Permission::create(['name' => 'Create:WorkOrderResource', 'guard_name' => 'web']));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->manager);

        Livewire::test(CreateWorkOrder::class)
            ->fillForm([
                'wo_eqm_id' => $this->equipment->eqm_id,
                'wo_prio_id' => 1,
                'wo_desc' => 'Hydraulic hose is leaking',
                'worker_ids' => [$this->firstTechnician->user_id, $this->secondTechnician->user_id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        Mail::assertQueued(WorkOrderAssignedMail::class, fn (WorkOrderAssignedMail $mail): bool => $mail->hasTo($this->firstTechnician->user_email)
            && $mail->hasCc($this->secondTechnician->user_email)
            && str_contains($mail->envelope()->subject, 'Action Required'));
    }

    public function test_a_work_order_the_manager_enters_late_is_numbered_by_its_date_requested(): void
    {
        DB::table('actions')->insert(['a_id' => 'create', 'a_name' => 'Create', 'a_past_tense' => 'Created']);
        DB::table('priorities')->insert(['prio_id' => 1, 'prio_name' => 'High']);
        // The equipment's page is only open to someone who may view that equipment.
        foreach (['Create:WorkOrderResource', 'ViewAny:EquipmentResource', 'View:EquipmentResource'] as $permission) {
            Role::findByName('manager')->givePermissionTo(Permission::create(['name' => $permission, 'guard_name' => 'web']));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->travelTo('2026-12-21 09:00:00');
        $this->actingAs($this->manager);

        // The work orders list's own create page, and the one opened from an equipment's page.
        foreach ([
            [CreateWorkOrder::class, [], 'WOM261218001'],
            [EquipmentCreateWorkOrder::class, ['parentRecord' => $this->equipment], 'WOM261218002'],
        ] as [$page, $parameters, $expected]) {
            Livewire::test($page, $parameters)
                ->fillForm([
                    'wo_eqm_id' => $this->equipment->eqm_id,
                    'wo_prio_id' => 1,
                    'wo_desc' => 'Hydraulic hose is leaking',
                    'worker_ids' => [$this->firstTechnician->user_id],
                    'wo_requested_dt' => '2026-12-18',
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $this->assertSame($expected, WorkOrder::query()->latest('wo_id')->value('wo_no'), $page);
        }
    }

    public function test_the_managers_actions_menu_does_not_hold_a_second_actions_button(): void
    {
        $header = collect($this->managerPage()->instance()->getCachedHeaderActions());

        $nested = $header->whereInstanceOf(ActionGroup::class)
            ->flatMap(fn (ActionGroup $group): array => $group->getActions())
            ->whereInstanceOf(ActionGroup::class);

        $this->assertNotEmpty($nested, 'The page has its own group inside the menu.');
        $this->assertTrue($nested->every(fn (ActionGroup $group): bool => ! $group->hasDropdown()), 'It is listed in the menu, not as another button.');
    }

    public function test_the_work_cannot_end_before_it_began(): void
    {
        $this->technicianPage($this->firstTechnician)
            ->callAction('requestCompletion', $this->completionAnswers([
                'wo_work_started_at' => '2026-12-17 10:30:00',
                'wo_work_ended_at' => '2026-12-17 08:00:00',
            ]))
            ->assertHasFormErrors(['wo_work_ended_at']);

        $this->assertSame('inprog', $this->workOrder->fresh()->wo_status_id);
    }

    public function test_the_second_technician_cannot_submit_again_and_sees_who_already_did(): void
    {
        $secondPage = $this->technicianPage($this->secondTechnician)->mountAction('requestCompletion');

        // The first technician submits while the second one still has the page open.
        $this->submitAsFirstTechnician();
        $this->actingAs($this->secondTechnician);

        $secondPage->callMountedAction();
        $this->assertPageWasOutOfDate();

        $workOrder = $this->workOrder->fresh();
        $this->assertSame('Worn hose', $workOrder->wo_root_cause);
        $this->assertSame($this->firstTechnician->user_id, $workOrder->wo_completion_requested_by);
        $this->assertSame(1, DB::table('work_order_logs')->count());

        $this->technicianPage($this->secondTechnician)->assertActionHidden('requestCompletion');
    }

    public function test_a_technician_who_is_not_assigned_cannot_submit(): void
    {
        $workOrder = TechnicianWorkOrder::query()->findOrFail($this->workOrder->wo_id);

        $this->assertFalse($this->outsideTechnician->can('requestCompletion', $workOrder));
        $this->assertFalse($this->outsideTechnician->can('addUpdate', $workOrder));
        $this->assertTrue($this->firstTechnician->can('requestCompletion', $workOrder));
    }

    public function test_the_manager_has_no_way_to_complete_the_work_order_directly(): void
    {
        $this->managerPage()->assertActionDoesNotExist('completeWorkOrder');
        $this->assertFalse($this->manager->can('approveCompletion', $this->workOrder));
    }

    public function test_the_manager_approves_the_submitted_work_and_it_is_completed(): void
    {
        $this->submitAsFirstTechnician();

        $this->managerPage()
            ->callAction('approve', ['wol_note' => 'Looks good'])
            ->assertHasNoFormErrors();

        $workOrder = $this->workOrder->fresh();
        $this->assertSame('cmp', $workOrder->wo_status_id);
        $this->assertNotNull($workOrder->wo_closed_dt);

        $log = DB::table('work_order_logs')->where('wol_a_id', 'approve')->sole();
        $this->assertSame('cmp', $log->wol_status_id);
        $this->assertSame($this->manager->user_id, (int) $log->wol_by);
    }

    public function test_the_manager_reads_the_answers_first_and_opens_them_only_to_correct_them(): void
    {
        $this->submitAsFirstTechnician();

        $this->managerPage()
            ->assertSee('Review &amp; Approve', escape: false)
            ->mountAction('approve')
            ->assertMountedActionModalSee(['What Was Found Wrong', 'Hose cracked near the fitting', 'Correct the answers'])
            ->assertMountedActionModalDontSee(['Reason for the Correction', 'Ano ang nakita mong sira?'])
            ->setActionData(['correct_answers' => true])
            ->assertMountedActionModalSee(['Reason for the Correction', 'What Was Found Wrong'])
            ->assertMountedActionModalDontSee('Ano ang nakita mong sira?');
    }

    public function test_switching_on_corrections_without_changing_anything_is_a_plain_approval(): void
    {
        $this->submitAsFirstTechnician();

        $this->managerPage()
            ->callAction('approve', ['correct_answers' => true])
            ->assertHasNoFormErrors();

        $workOrder = $this->workOrder->fresh();
        $this->assertSame('cmp', $workOrder->wo_status_id);
        $this->assertNull($workOrder->wo_completion_corrections);
        $this->assertSame('Approved', DB::table('work_order_logs')->where('wol_a_id', 'approve')->sole()->wol_a_log);
    }

    public function test_a_correction_needs_a_reason(): void
    {
        $this->submitAsFirstTechnician();

        $this->managerPage()
            ->callAction('approve', ['correct_answers' => true, 'correction' => ['wo_root_cause' => 'Loose clamp']])
            ->assertHasFormErrors(['correction_reason' => 'required']);

        $this->assertSame('pca', $this->workOrder->fresh()->wo_status_id);
        $this->assertSame('Worn hose', $this->workOrder->fresh()->wo_root_cause);
    }

    public function test_the_managers_correction_is_saved_and_what_the_technician_wrote_is_kept(): void
    {
        $this->submitAsFirstTechnician();

        $this->managerPage()
            ->callAction('approve', [
                'correct_answers' => true,
                'correction' => ['wo_root_cause' => 'Loose clamp'],
                'correction_reason' => 'The clamp was the problem',
                'wol_note' => 'Good work',
            ])
            ->assertHasNoFormErrors();

        $workOrder = $this->workOrder->fresh();
        $this->assertSame('cmp', $workOrder->wo_status_id);
        $this->assertSame('Loose clamp', $workOrder->wo_root_cause);
        $this->assertSame('Replaced the hose', $workOrder->wo_corrective_action);
        $this->assertSame([
            'by_name' => $this->manager->full_name,
            'reason' => 'The clamp was the problem',
            'changes' => [['field' => 'Cause of the Damage', 'from' => 'Worn hose', 'to' => 'Loose clamp']],
        ], $workOrder->wo_completion_corrections);

        $log = DB::table('work_order_logs')->where('wol_a_id', 'approve')->sole();
        $this->assertSame('Approved with Corrections', $log->wol_a_log);
        $this->assertSame('Good work', $log->wol_note);

        Mail::assertQueued(WorkOrderApprovalMail::class, fn (WorkOrderApprovalMail $mail): bool => str_contains($mail->render(), 'Cause of the Damage: Worn hose → Loose clamp'));

        // One row per corrected answer, so the two versions sit side by side.
        $this->managerPage()
            ->assertSee(['Corrected by Manager', 'The clamp was the problem', "Technician's Answer", "Manager's Correction"])
            ->assertSeeInOrder(["Technician's Answer", "Manager's Correction", 'Cause of the Damage', 'Worn hose', 'Loose clamp'])
            ->assertDontSee('Worn hose → Loose clamp');

        $this->technicianPage($this->firstTechnician)
            ->assertSee(['Itinama ng Manager', 'The clamp was the problem', 'Sagot ng Technician', 'Pagtama ng Manager'])
            ->assertSeeInOrder(['Sagot ng Technician', 'Pagtama ng Manager', 'Dahilan ng pagkasira', 'Worn hose', 'Loose clamp'])
            ->assertDontSee('Worn hose → Loose clamp');
    }

    public function test_correcting_parts_replaced_to_none_clears_the_details_and_records_it(): void
    {
        $this->submitAsFirstTechnician();

        $this->managerPage()
            ->callAction('approve', ['correct_answers' => true, 'correction' => ['wo_parts_replaced' => 0], 'correction_reason' => 'No part was taken out'])
            ->assertHasNoFormErrors();

        $workOrder = $this->workOrder->fresh();
        $this->assertFalse($workOrder->wo_parts_replaced);
        $this->assertNull($workOrder->wo_parts_details);
        $this->assertSame([['field' => 'Parts Replaced', 'from' => 'Hose 1/2 inch, part no. H-120', 'to' => 'No parts replaced']], $workOrder->wo_completion_corrections['changes']);
    }

    public function test_a_correction_cannot_finish_the_work_before_it_started_and_never_touches_the_photos(): void
    {
        Storage::fake(config('filament.default_filesystem_disk'));
        $this->submitAsFirstTechnician();
        $this->workOrder->fresh()->forceFill(['wo_completion_attachments' => ['work-orders/after.jpg']])->save();

        $this->managerPage()
            ->callAction('approve', ['correct_answers' => true, 'correction' => ['wo_work_ended_at' => '2026-12-17 07:00:00'], 'correction_reason' => 'Wrong time'])
            ->assertHasFormErrors(['correction.wo_work_ended_at']);

        $this->managerPage()
            ->callAction('approve', ['correct_answers' => true, 'correction' => ['wo_work_ended_at' => '2026-12-17 11:00:00'], 'correction_reason' => 'Wrong time'])
            ->assertHasNoFormErrors();

        $workOrder = $this->workOrder->fresh();
        $this->assertSame('11:00', $workOrder->wo_work_ended_at->format('H:i'));
        $this->assertSame(['work-orders/after.jpg'], $workOrder->wo_completion_attachments);
        $this->assertSame(['Work Time'], array_column($workOrder->wo_completion_corrections['changes'], 'field'));
    }

    public function test_the_manager_must_say_what_to_fix_when_sending_the_work_back(): void
    {
        $this->submitAsFirstTechnician();

        $this->managerPage()
            ->callAction('reject', ['wol_note' => ''])
            ->assertHasFormErrors(['wol_note' => 'required']);

        $this->assertSame('pca', $this->workOrder->fresh()->wo_status_id);
    }

    public function test_sending_the_work_back_returns_it_to_the_technicians_without_closing_it(): void
    {
        $this->submitAsFirstTechnician();

        $this->managerPage()
            ->callAction('reject', ['wol_note' => 'Photo of the new hose is missing'])
            ->assertHasNoFormErrors();

        $workOrder = $this->workOrder->fresh();
        // Back with the technicians, as work in progress, with what to fix.
        $this->assertSame('inprog', $workOrder->wo_status_id);
        $this->assertNull($workOrder->wo_closed_dt);
        $this->assertSame('Photo of the new hose is missing', $workOrder->sendBackNote());
        $this->technicianPage($this->firstTechnician)
            ->assertSee('Ibinalik ng manager')
            ->assertSee('Photo of the new hose is missing');
        $this->assertStringContainsString('Completion rejected by', json_encode(app(WorkOrderPrintForm::class)->fields($workOrder)));

        // Once it is submitted again the note no longer applies.
        $this->submitAsFirstTechnician();
        $this->assertNull($this->workOrder->fresh()->sendBackNote());
    }

    public function test_work_in_progress_that_was_never_sent_back_shows_no_notice(): void
    {
        $this->assertFalse($this->workOrder->fresh()->wasSentBack());
        $this->technicianPage($this->firstTechnician)->assertDontSee('Sent back by the manager');
    }

    public function test_the_in_progress_status_is_spelled_without_a_hyphen(): void
    {
        DB::table('statuses')->where('status_id', 'inprog')->update(['status_title' => 'In-Progress']);
        DB::table('work_order_logs')->insert(['wol_wo_id' => $this->workOrder->wo_id, 'wol_status_id' => 'inprog', 'wol_status_log' => 'In-Progress']);

        (require base_path('database/migrations/2026_12_18_103631_rename_in_progress_status_title.php'))->up();

        $this->assertSame('In Progress', DB::table('statuses')->where('status_id', 'inprog')->value('status_title'));
        $this->assertSame(0, DB::table('work_order_logs')->where('wol_status_log', 'In-Progress')->count());
    }

    public function test_after_being_sent_back_either_technician_can_fix_and_submit_again_with_the_form_filled_in(): void
    {
        $this->submitAsFirstTechnician();
        $this->managerPage()->callAction('reject', ['wol_note' => 'Add the part number']);

        $this->technicianPage($this->secondTechnician)
            ->mountAction('requestCompletion')
            ->assertSchemaStateSet([
                'wo_root_cause' => 'Worn hose',
                'wo_corrective_action' => 'Replaced the hose',
                'wo_failure_codes' => ['ARLK', 'BRNG'],
            ]);

        $this->assertTrue($this->secondTechnician->can('addUpdate', TechnicianWorkOrder::query()->findOrFail($this->workOrder->wo_id)));

        $this->technicianPage($this->secondTechnician)
            ->callAction('requestCompletion', $this->completionAnswers(['wo_parts_details' => 'Hose 1/2 inch, part no. H-120, qty 1']))
            ->assertHasNoFormErrors();

        $workOrder = $this->workOrder->fresh();
        $this->assertSame('pca', $workOrder->wo_status_id);
        $this->assertSame('Hose 1/2 inch, part no. H-120, qty 1', $workOrder->wo_parts_details);
        $this->assertSame($this->secondTechnician->user_id, $workOrder->wo_completion_requested_by);
    }

    public function test_an_out_of_date_manager_page_cannot_approve_work_that_was_already_sent_back(): void
    {
        $this->submitAsFirstTechnician();

        // The manager has the work order open in two tabs.
        $firstTab = $this->managerPage();
        $secondTab = $this->managerPage()->mountAction('approve');

        $firstTab->callAction('reject', ['wol_note' => 'Add the part number'])->assertHasNoFormErrors();
        $this->assertSame('inprog', $this->workOrder->fresh()->wo_status_id);

        $secondTab->callMountedAction();
        $this->assertPageWasOutOfDate();

        $workOrder = $this->workOrder->fresh();
        $this->assertSame('inprog', $workOrder->wo_status_id);
        $this->assertNull($workOrder->wo_closed_dt);
        $this->assertSame(0, DB::table('work_order_logs')->where('wol_a_id', 'approve')->count());
    }

    public function test_an_out_of_date_manager_page_cannot_send_back_work_that_was_already_approved(): void
    {
        $this->submitAsFirstTechnician();

        $firstTab = $this->managerPage();
        $secondTab = $this->managerPage()->mountAction('reject');

        $firstTab->callAction('approve', ['wol_note' => 'Looks good']);
        $secondTab->callMountedAction();
        $this->assertPageWasOutOfDate();

        $this->assertSame('cmp', $this->workOrder->fresh()->wo_status_id);
        $this->assertSame(0, DB::table('work_order_logs')->where('wol_a_id', 'reject')->count());
    }

    public function test_the_manager_can_cancel_while_in_progress_waiting_or_returned_but_not_when_completed(): void
    {
        foreach (['inprog', 'pca', 'rca'] as $status) {
            $this->workOrder->forceFill(['wo_status_id' => $status])->save();
            $this->assertTrue($this->manager->can('cancelWorkOrder', $this->workOrder->fresh()), $status);
        }

        $this->workOrder->forceFill(['wo_status_id' => 'cmp'])->save();
        $this->assertFalse($this->manager->can('cancelWorkOrder', $this->workOrder->fresh()));
    }

    public function test_the_manager_sees_the_daily_work_reports_on_the_work_order(): void
    {
        $report = ReportSubmission::create([
            'rs_wo_id' => $this->workOrder->wo_id,
            'rs_work_date' => today()->toDateString(),
            'rs_submitted_by' => $this->firstTechnician->user_id,
            'rs_submitted_dt' => now(),
        ]);
        $report->workers()->sync([$this->secondTechnician->user_id]);

        $this->assertContains(ReportSubmissionsRelationManager::class, WorkOrderResource::getRelations());
        $this->assertContains(ReportSubmissionsRelationManager::class, EquipmentWorkOrderResource::getRelations());

        $this->actingAs($this->manager);

        Livewire::test(ReportSubmissionsRelationManager::class, ['ownerRecord' => $this->workOrder, 'pageClass' => ViewWorkOrder::class])
            ->assertCanSeeTableRecords([$report])
            ->assertSee('Daily Work Reports')
            ->assertActionDoesNotExist(TestAction::make('create')->table())
            ->assertActionDoesNotExist(TestAction::make('edit')->table($report))
            ->assertActionDoesNotExist(TestAction::make('delete')->table($report));
    }

    public function test_the_manager_reads_work_waiting_for_approval_as_pending_completion_approval(): void
    {
        $this->submitAsFirstTechnician();

        $this->managerPage()
            ->assertSee('Pending Completion Approval')
            ->assertDontSee('Waiting for Manager Approval');

        $this->technicianPage($this->firstTechnician)
            ->assertSee('Naghihintay ng Approval')
            ->assertDontSee('Pending Completion Approval');
    }

    public function test_the_managers_work_order_page_refreshes_itself_every_20_seconds(): void
    {
        $page = $this->managerPage()
            ->assertSeeHtml('wire:poll.20s="$refresh"')
            ->assertActionHidden('approve');

        $this->submitAsFirstTechnician();
        $this->actingAs($this->manager);

        // What the poll does: the status and the buttons catch up without reloading the page.
        $page->call('$refresh')
            ->assertSee('Pending Completion Approval')
            ->assertActionVisible('approve');
    }

    public function test_the_technicians_work_order_page_refreshes_itself_every_20_seconds(): void
    {
        $this->technicianPage($this->firstTechnician)->assertSeeHtml('wire:poll.20s="$refresh"');
    }

    public function test_the_work_order_tables_of_technicians_and_managers_refresh_every_20_seconds(): void
    {
        // The list sorts its filter choices with MySQL's FIELD(), which SQLite does not have.
        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', fn ($value, ...$list): int => (int) array_search($value, $list, false) + 1);
        $onPage = fn (string $pageClass): array => ['ownerRecord' => $this->workOrder, 'pageClass' => $pageClass];

        $tables = [
            [$this->manager, ListWorkOrders::class, []],
            [$this->manager, ApprovalsQueueWidget::class, []],
            [$this->manager, LogUpdatesRelationManager::class, $onPage(ViewWorkOrder::class)],
            [$this->manager, ReportSubmissionsRelationManager::class, $onPage(ViewWorkOrder::class)],
            [$this->manager, LogsRelationManager::class, $onPage(ViewWorkOrder::class)],
            [$this->manager, EquipmentLogUpdatesRelationManager::class, $onPage(EquipmentViewWorkOrder::class)],
            [$this->manager, EquipmentLogsRelationManager::class, $onPage(EquipmentViewWorkOrder::class)],
            [$this->manager, WorkOrdersRelationManager::class, ['ownerRecord' => $this->equipment, 'pageClass' => ViewEquipment::class]],
            [$this->firstTechnician, ListTechnicianWorkOrders::class, []],
            [$this->firstTechnician, MyPendingWorkOrdersWidget::class, []],
            [$this->firstTechnician, TechnicianLogUpdatesRelationManager::class, $onPage(ViewTechnicianWorkOrder::class)],
            [$this->firstTechnician, TechnicianReportSubmissionsRelationManager::class, $onPage(ViewTechnicianWorkOrder::class)],
            [$this->firstTechnician, TechnicianLogsRelationManager::class, $onPage(ViewTechnicianWorkOrder::class)],
        ];

        foreach ($tables as [$user, $component, $parameters]) {
            $this->actingAs($user);

            $this->assertSame('20s', Livewire::test($component, $parameters)->instance()->getTable()->getPollingInterval(), $component);
        }

        // These read records this test database does not have; ask the table itself instead of drawing it.
        foreach ([ArrivalReportsRelationManager::class, InspectionsRelationManager::class, NotesRelationManager::class, EquipmentNotesRelationManager::class] as $component) {
            $instance = app($component);
            $instance->ownerRecord = $this->workOrder;
            $instance->pageClass = ViewWorkOrder::class;

            $this->assertSame('20s', $instance->table(Table::make($instance))->getPollingInterval(), $component);
        }
    }

    public function test_technicians_named_in_a_daily_report_become_assigned_technicians(): void
    {
        $this->technicianPage($this->firstTechnician)
            ->callAction('addReport', [
                'rs_work_date' => today()->toDateString(),
                'rs_worker_ids' => [$this->firstTechnician->user_id, $this->outsideTechnician->user_id],
            ])
            ->assertHasNoFormErrors()
            ->assertNotified('Report submitted successfully.');

        // Added without a duplicate, and nobody already assigned is taken off.
        $this->assertEqualsCanonicalizing(
            [$this->firstTechnician->user_id, $this->secondTechnician->user_id, $this->outsideTechnician->user_id],
            $this->workOrder->workers()->pluck('user_id')->all(),
        );
        $this->technicianPage($this->outsideTechnician)->assertActionVisible('requestCompletion');
    }

    public function test_the_work_order_page_says_who_the_defective_parts_were_returned_to(): void
    {
        $this->submitAsFirstTechnician();

        $pages = [
            'Defective Parts Returned To' => $this->managerPage(),
            'Saan isinauli ang sirang parts' => $this->technicianPage($this->firstTechnician),
        ];

        foreach ($pages as $label => $page) {
            $page->assertSee($label)
                ->assertSee('Warehouse')
                ->assertDontSee('Returned to Warehouse');
        }
    }

    public function test_the_managers_lists_show_pending_completion_approval_too(): void
    {
        // The list sorts its filter choices with MySQL's FIELD(), which SQLite does not have.
        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', fn ($value, ...$list): int => (int) array_search($value, $list, false) + 1);
        $this->submitAsFirstTechnician();
        $this->actingAs($this->manager);

        $assetPage = ['ownerRecord' => $this->equipment, 'pageClass' => ViewEquipment::class];

        foreach ([
            ListWorkOrders::class => [],
            ApprovalsQueueWidget::class => [],
            WorkOrderReport::class => [],
            WorkOrdersRelationManager::class => $assetPage,
        ] as $list => $parameters) {
            Livewire::test($list, $parameters)
                ->assertTableColumnFormattedStateSet('status.status_title', 'Pending Completion Approval', $this->workOrder->wo_id)
                ->assertDontSee('Waiting for Manager Approval');
        }
    }

    public function test_statuses_waiting_for_the_manager_are_colored_amber(): void
    {
        DB::table('statuses')->where('status_id', 'pca')->update(['status_color' => 'primary']);
        DB::table('statuses')->insert(['status_id' => 'pndwor', 'status_title' => 'New Request - Waiting for Manager', 'status_color' => 'primary']);

        (require base_path('database/migrations/2026_12_18_091731_color_statuses_waiting_for_the_manager_as_warning.php'))->up();

        $colors = DB::table('statuses')->pluck('status_color', 'status_id');
        $this->assertSame('warning', $colors['pca']);
        $this->assertSame('warning', $colors['pndwor']);
        $this->assertSame('success', $colors['cmp']);
    }

    public function test_a_technicians_dashboard_lists_the_work_orders_they_still_have_to_act_on(): void
    {
        $returned = $this->otherWorkOrder('inprog', $this->firstTechnician);
        $returned->update(['wo_completion_requested_dt' => now()]);
        $waitingForManager = $this->otherWorkOrder('pca', $this->firstTechnician);
        $completed = $this->otherWorkOrder('cmp', $this->firstTechnician);
        $someoneElses = $this->otherWorkOrder('inprog', $this->outsideTechnician);
        $this->actingAs($this->firstTechnician);

        $this->assertTrue(MyPendingWorkOrdersWidget::canView());

        Livewire::test(MyPendingWorkOrdersWidget::class)
            ->assertSee('My Pending Work Orders')
            ->assertSee('Sent back by the manager')
            // Sent back work comes first, work already with the manager last.
            ->assertCanSeeTableRecords([TechnicianWorkOrder::find($returned->wo_id), TechnicianWorkOrder::find($this->workOrder->wo_id), TechnicianWorkOrder::find($waitingForManager->wo_id)], inOrder: true)
            ->assertCanNotSeeTableRecords(TechnicianWorkOrder::findMany([$completed->wo_id, $someoneElses->wo_id]))
            ->assertSeeHtml(TechnicianWorkOrderResource::getUrl('view', ['record' => $returned->wo_id]));

        $this->actingAs($this->manager);
        $this->assertFalse(MyPendingWorkOrdersWidget::canView());
        Livewire::test(ApprovalsQueueWidget::class)->assertSee('Waiting for Your Approval');
    }

    public function test_what_is_waiting_for_someone_is_at_the_top_of_the_dashboard(): void
    {
        foreach ([MyPendingWorkOrdersWidget::class, ApprovalsQueueWidget::class] as $workOrders) {
            $this->assertLessThan(InspectionsWaitingWidget::getSort(), $workOrders::getSort(), $workOrders);
        }

        $this->assertLessThan(DashboardStatsOverview::getSort(), InspectionsWaitingWidget::getSort());
    }

    public function test_the_managers_dashboard_shows_when_each_work_order_was_last_logged_not_when_it_was_submitted(): void
    {
        $this->travelTo('2026-12-18 12:00:00');
        $submitted = $this->otherWorkOrder('pca', $this->firstTechnician);
        $submitted->update(['wo_created_dt' => now()->subDays(9)]);
        $this->logged($submitted, 'create', 'Created', now()->subDays(9));
        $this->logged($submitted, 'reqcom', 'Submitted Completed Work', now()->subHours(2));
        $sentAgain = $this->otherWorkOrder('pca', $this->secondTechnician);
        $sentAgain->update(['wo_created_dt' => now()->subDay()]);
        $this->logged($sentAgain, 'reqcom', 'Submitted Completed Work', now()->subHours(5));
        $this->actingAs($this->manager);

        Livewire::test(ApprovalsQueueWidget::class)
            ->assertSee('Huling Nangyari')
            ->assertDontSee('Last Update')
            ->assertDontSee('Date Submitted')
            ->assertTableColumnFormattedStateSet('last_logged_at', '2 hours ago', $submitted->wo_id)
            ->assertTableColumnHasDescription('last_logged_at', 'Submitted Completed Work · Dec 18, 2026 10:00 AM', $submitted->wo_id)
            // Waiting the longest since its last entry comes first, however old the work order is.
            ->assertCanSeeTableRecords([$sentAgain, $submitted], inOrder: true);
    }

    public function test_a_technicians_dashboard_says_what_was_logged_last_and_when(): void
    {
        $this->travelTo('2026-12-18 12:00:00');
        $this->logged($this->workOrder, 'create', 'Created', now()->subDays(3));
        $sentBack = $this->otherWorkOrder('inprog', $this->firstTechnician);
        $sentBack->update(['wo_completion_requested_dt' => now()->subDay()]);
        $this->logged($sentBack, 'reqcom', 'Submitted Completed Work', now()->subDay());
        $this->logged($sentBack, 'reject', 'Rejected', now()->subHour());
        $neverLogged = $this->otherWorkOrder('inprog', $this->firstTechnician);
        $neverLogged->update(['wo_created_dt' => now()->subDays(10)]);
        $this->actingAs($this->firstTechnician);

        Livewire::test(MyPendingWorkOrdersWidget::class)
            ->assertTableColumnHasDescription('status.status_title', 'Sent back by the manager · 1 hour ago', $sentBack->wo_id)
            ->assertTableColumnHasDescription('status.status_title', 'Created · 3 days ago', $this->workOrder->wo_id)
            ->assertTableColumnHasDescription('status.status_title', 'Created · 1 week ago', $neverLogged->wo_id)
            ->assertCanSeeTableRecords(TechnicianWorkOrder::query()->findMany([$sentBack->wo_id, $neverLogged->wo_id, $this->workOrder->wo_id])
                ->sortBy(fn (TechnicianWorkOrder $record): int => array_search($record->wo_id, [$sentBack->wo_id, $neverLogged->wo_id, $this->workOrder->wo_id], true))
                ->values(), inOrder: true);
    }

    private function logged(WorkOrder $workOrder, string $actionId, string $pastTense, CarbonInterface $at): void
    {
        $workOrder->logs()->create(['wol_a_id' => $actionId, 'wol_a_log' => $pastTense, 'wol_dt' => $at]);
    }

    public function test_the_status_is_right_under_the_page_title_so_a_phone_user_does_not_scroll_for_it(): void
    {
        foreach (['ViewAny:RequestorWorkOrderResource', 'View:RequestorWorkOrderResource', 'ViewAny:EquipmentResource', 'View:EquipmentResource'] as $permission) {
            $this->manager->givePermissionTo(Permission::create(['name' => $permission, 'guard_name' => 'web']));
        }

        $technician = $this->technicianPage($this->firstTechnician)->assertSeeHtml('fi-header-subheading');
        $this->assertSame('Status: Ginagawa Pa', $this->underTitle($technician));

        // The page shows the new status right after the button that changed it.
        $technician->callAction('requestCompletion', $this->completionAnswers())->assertHasNoFormErrors();
        $this->assertSame('Status: Naghihintay ng Approval', $this->underTitle($technician));

        $this->actingAs($this->manager);
        $onAsset = ['record' => $this->workOrder->wo_id, 'parentRecord' => $this->equipment];

        foreach ([
            $this->managerPage(),
            Livewire::test(EquipmentViewWorkOrder::class, $onAsset),
        ] as $page) {
            $this->assertSame('Status: Pending Completion Approval', $this->underTitle($page));
        }

        $this->assertSame('Status: Pending Completion Approval', $this->underTitle(Livewire::test(ViewRequestorWorkOrder::class, ['record' => $this->workOrder->wo_id])));
    }

    public function test_a_page_with_only_an_edit_button_gives_it_an_icon_for_the_round_phone_button(): void
    {
        foreach (['ViewAny:DepartmentResource', 'View:DepartmentResource', 'Update:DepartmentResource'] as $permission) {
            $this->manager->givePermissionTo(Permission::create(['name' => $permission, 'guard_name' => 'web']));
        }

        $this->actingAs($this->manager);

        $edit = collect(Livewire::test(ViewDepartment::class, ['record' => 1])->instance()->getCachedHeaderActions())->last();

        $this->assertSame('edit', $edit->getName());
        $this->assertNotNull($edit->getIcon());
        $this->assertStringContainsString('ems-floating-actions', (string) $edit->getExtraAttributeBag()->get('class'));
    }

    public function test_managers_who_may_send_completed_work_back_may_also_approve_it(): void
    {
        // The roles as they were: sending back was ticked for managers, approving never was.
        Role::findByName('manager')->revokePermissionTo('ApproveCompletion:WorkOrderResource');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->submitAsFirstTechnician();
        $this->actingAs($this->manager->fresh());
        $this->assertFalse(auth()->user()->can('approveCompletion', $this->workOrder->fresh()));

        (require base_path('database/migrations/2026_12_18_120000_let_managers_approve_completed_work.php'))->up();

        $this->actingAs($this->manager->fresh());
        Livewire::test(ViewWorkOrder::class, ['record' => $this->workOrder->wo_id])
            ->assertActionVisible('approve')
            ->assertActionVisible('reject');
        $this->assertFalse(Role::findByName('technician')->hasPermissionTo('ApproveCompletion:WorkOrderResource'));
    }

    private function underTitle(Testable $page): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $page->instance()->getSubheading())));
    }

    private function otherWorkOrder(string $status, AppUser $technician): WorkOrder
    {
        $workOrder = $this->workOrder->replicate();
        $workOrder->forceFill(['wo_no' => "WO-{$status}-{$technician->user_id}", 'wo_status_id' => $status])->save();
        $workOrder->workers()->sync([$technician->user_id]);

        return $workOrder;
    }

    public function test_a_technicians_work_order_tables_start_with_only_four_columns(): void
    {
        $this->actingAs($this->firstTechnician);

        foreach ([ListTechnicianWorkOrders::class, MyPendingWorkOrdersWidget::class] as $page) {
            $shown = collect(Livewire::test($page)->instance()->getTable()->getColumns())
                ->reject(fn (Column $column): bool => $column->isHidden() || $column->isToggledHidden())
                ->keys()
                ->all();

            $this->assertSame(['wo_no', 'equipment.eqm_name', 'priority.prio_name', 'status.status_title'], $shown, $page);
        }
    }

    public function test_the_photos_of_the_finished_work_can_be_opened_and_downloaded(): void
    {
        Storage::fake(config('filament.default_filesystem_disk'));
        $this->submitAsFirstTechnician();
        $this->workOrder->fresh()->update(['wo_completion_attachments' => ['finished.jpg', 'gauge.png']]);

        foreach ([$this->managerPage(), $this->technicianPage($this->firstTechnician)] as $page) {
            $page->assertSeeHtml('download="finished.jpg"')
                ->assertSeeHtml('download="gauge.png"')
                ->assertSeeHtml('data-viewer-gallery');
        }
    }

    public function test_the_photos_of_a_progress_update_can_be_opened_and_downloaded(): void
    {
        Storage::fake(config('filament.default_filesystem_disk'));
        $update = WorkOrderLogUpdate::create([
            'wolu_wo_id' => $this->workOrder->wo_id,
            'wolu_update_note' => 'Hose replaced',
            'wolu_attachments' => ['hose.jpg'],
            'wolu_by' => $this->firstTechnician->user_id,
            'wolu_dt' => now(),
        ]);

        foreach ([
            [$this->manager, LogUpdatesRelationManager::class, ViewWorkOrder::class],
            [$this->manager, EquipmentLogUpdatesRelationManager::class, ViewWorkOrder::class],
            [$this->firstTechnician, TechnicianLogUpdatesRelationManager::class, ViewTechnicianWorkOrder::class],
        ] as [$user, $tab, $pageClass]) {
            $this->actingAs($user);

            $component = Livewire::test($tab, ['ownerRecord' => $this->workOrder, 'pageClass' => $pageClass])
                ->mountAction(TestAction::make('view')->table($update))
                ->instance();
            // The window is not part of the test page's HTML, so its layout is rendered directly.
            $window = $component->getSchema($component->getMountedActionSchemaName())->toHtml();

            $this->assertStringContainsString('download="hose.jpg"', $window, $tab);
            $this->assertStringContainsString('data-viewer-gallery', $window, $tab);
        }
    }
}
