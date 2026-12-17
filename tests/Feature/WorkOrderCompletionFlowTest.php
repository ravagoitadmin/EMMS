<?php

namespace Tests\Feature;

use App\Filament\Resources\TechnicianWorkOrders\Pages\ViewTechnicianWorkOrder;
use App\Filament\Resources\WorkOrders\Pages\CreateWorkOrder;
use App\Filament\Resources\WorkOrders\Pages\ViewWorkOrder;
use App\Filament\Support\WorkOrderFields;
use App\Mail\WorkOrderAssignedMail;
use App\Models\AppUser;
use App\Models\AssetType;
use App\Models\Equipment;
use App\Models\TechnicianWorkOrder;
use App\Models\WorkOrder;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Wizard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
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

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        AssetType::flushIdCache();

        foreach ([
            'manager' => ['ViewAny:WorkOrderResource', 'View:WorkOrderResource', 'AddUpdate:WorkOrderResource', 'ApproveCompletion:WorkOrderResource', 'RejectCompletion:WorkOrderResource', 'CancelWorkOrder:WorkOrderResource'],
            'technician' => ['ViewAny:TechnicianWorkOrderResource', 'View:TechnicianWorkOrderResource', 'AddUpdate:TechnicianWorkOrderResource', 'RequestCompletion:TechnicianWorkOrderResource'],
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

        $this->assertSame([1, 3], array_keys(WorkOrderFields::workTypeOptions(1)));
        $this->assertSame([2, 3], array_keys(WorkOrderFields::workTypeOptions(2)));
        $this->assertSame([4, 5, 6, 7, 8, 9], array_keys(WorkOrderFields::workTypeOptions(3)));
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
        $this->assertNull(WorkOrderFields::defaultWorkType(3), 'Preventive has six types, so nothing is chosen for them.');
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

        $this->assertSame([1, 3], array_keys($workType->getOptions()));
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
        $this->assertSame('rca', $workOrder->wo_status_id);
        $this->assertNull($workOrder->wo_closed_dt);
        $this->assertSame('Photo of the new hose is missing', $workOrder->sendBackNote());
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
        $this->assertSame('rca', $this->workOrder->fresh()->wo_status_id);

        $secondTab->callMountedAction();
        $this->assertPageWasOutOfDate();

        $workOrder = $this->workOrder->fresh();
        $this->assertSame('rca', $workOrder->wo_status_id);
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
}
