<?php

namespace Tests\Feature;

use App\Filament\Resources\Equipment\Resources\WorkOrders\Pages\ViewWorkOrder as EquipmentViewWorkOrder;
use App\Filament\Resources\WorkOrders\Pages\ViewWorkOrder;
use App\Models\AppUser;
use App\Models\AssetType;
use App\Models\Equipment;
use App\Models\WorkOrder;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CompleteWorkOrderTest extends TestCase
{
    private Equipment $equipment;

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
            $table->text('wo_note')->nullable();
            $table->text('wo_root_cause')->nullable();
            $table->text('wo_corrective_action')->nullable();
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

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        AssetType::flushIdCache();
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);

        DB::table('departments')->insert(['dep_id' => 1, 'dep_code' => 'MECH', 'dep_name' => 'Mechanical']);
        DB::table('statuses')->insert([
            ['status_id' => 'inprog', 'status_title' => 'In Progress', 'status_color' => 'info'],
            ['status_id' => 'cmp', 'status_title' => 'Completed', 'status_color' => 'success'],
        ]);
        DB::table('actions')->insert(['a_id' => 'cwo', 'a_name' => 'Complete', 'a_past_tense' => 'Completed']);

        $this->equipment = Equipment::factory()->equipment()->create();
        $this->workOrder = WorkOrder::query()->forceCreate([
            'wo_no' => 'WO-MECH-1',
            'wo_eqm_id' => $this->equipment->eqm_id,
            'wo_dep_id' => 1,
            'wo_status_id' => 'inprog',
            'wo_desc' => 'Leaking hydraulic hose',
            'wo_created_dt' => now(),
        ]);

        $user = AppUser::create(['user_fname' => 'Ana', 'user_lname' => 'Reyes', 'user_email' => 'ana@example.com', 'user_dep_id' => 1, 'is_active' => true]);
        $user->assignRole('super_admin');
        $this->actingAs($user);

        Filament::setCurrentPanel('admin');
    }

    public function test_a_work_order_can_be_completed_without_a_note(): void
    {
        Livewire::test(ViewWorkOrder::class, ['record' => $this->workOrder->wo_id])
            ->callAction('completeWorkOrder', [
                'wo_root_cause' => 'Worn hose',
                'wo_corrective_action' => 'Replaced the hose',
                'wol_note' => '',
            ])
            ->assertHasNoFormErrors()
            ->assertNotified('Work order completed.');

        $workOrder = $this->workOrder->fresh();
        $this->assertSame('cmp', $workOrder->wo_status_id);
        $this->assertSame('Worn hose', $workOrder->wo_root_cause);
        $this->assertNotNull($workOrder->wo_closed_dt);

        $log = DB::table('work_order_logs')->where('wol_wo_id', $this->workOrder->wo_id)->sole();
        $this->assertSame('cwo', $log->wol_a_id);
        $this->assertNull($log->wol_note);
    }

    public function test_a_note_given_on_completion_is_still_saved(): void
    {
        Livewire::test(ViewWorkOrder::class, ['record' => $this->workOrder->wo_id])
            ->callAction('completeWorkOrder', [
                'wo_root_cause' => 'Worn hose',
                'wo_corrective_action' => 'Replaced the hose',
                'wol_note' => 'Check again next month',
            ])
            ->assertHasNoFormErrors();

        $this->assertSame('Check again next month', DB::table('work_order_logs')->value('wol_note'));
    }

    public function test_root_cause_and_corrective_action_are_still_required(): void
    {
        Livewire::test(ViewWorkOrder::class, ['record' => $this->workOrder->wo_id])
            ->callAction('completeWorkOrder', [
                'wo_root_cause' => '',
                'wo_corrective_action' => '',
                'wol_note' => '',
            ])
            ->assertHasFormErrors(['wo_root_cause' => 'required', 'wo_corrective_action' => 'required']);

        $this->assertSame('inprog', $this->workOrder->fresh()->wo_status_id);
    }

    public function test_the_note_is_also_optional_on_the_equipments_work_order_page(): void
    {
        Livewire::test(EquipmentViewWorkOrder::class, [
            'record' => $this->workOrder->wo_id,
            'parentRecord' => $this->equipment,
        ])
            ->callAction('completeWorkOrder', [
                'wo_root_cause' => 'Worn hose',
                'wo_corrective_action' => 'Replaced the hose',
                'wol_note' => '',
            ])
            ->assertHasNoFormErrors();

        $this->assertSame('cmp', $this->workOrder->fresh()->wo_status_id);
        $this->assertNull(DB::table('work_order_logs')->value('wol_note'));
    }
}
