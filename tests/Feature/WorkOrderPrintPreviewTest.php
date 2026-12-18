<?php

namespace Tests\Feature;

use App\Filament\Resources\Equipment\Resources\WorkOrders\Pages\ViewWorkOrder as EquipmentViewWorkOrder;
use App\Filament\Resources\WorkOrders\Pages\ViewWorkOrder;
use App\Models\AppUser;
use App\Models\AssetType;
use App\Models\Equipment;
use App\Models\WorkOrder;
use App\Services\WorkOrders\WorkOrderPrintForm;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * "Preview" opens the printable work order in the browser with the print dialog ready, for the same people as
 * "Export PDF": managers who may view the work order, once the work order is completed and closed.
 */
class WorkOrderPrintPreviewTest extends TestCase
{
    private Equipment $equipment;

    private WorkOrder $workOrder;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);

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
            $table->text('wo_req_desc')->nullable();
            $table->text('wo_desc')->nullable();
            $table->text('wo_attachments')->nullable();
            $table->unsignedBigInteger('wo_created_by')->nullable();
            $table->timestamp('wo_created_dt')->nullable();
            $table->timestamp('wo_requested_dt')->nullable();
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
            $table->text('wol_note')->nullable();
            $table->unsignedBigInteger('wol_by')->nullable();
            $table->timestamp('wol_dt')->nullable();
        });

        Schema::create('work_order_log_updates', function (Blueprint $table): void {
            $table->id('wolu_id');
            $table->unsignedBigInteger('wolu_wo_id');
            $table->text('wolu_update_note');
            $table->unsignedBigInteger('wolu_by')->nullable();
            $table->timestamp('wolu_dt')->nullable();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        AssetType::flushIdCache();

        $viewing = collect(['ViewAny:WorkOrderResource', 'View:WorkOrderResource'])
            ->map(fn (string $name): Permission => Permission::create(['name' => $name, 'guard_name' => 'web']));

        foreach (['manager', 'technician'] as $role) {
            Role::create(['name' => $role, 'guard_name' => 'web'])->givePermissionTo($viewing);
        }

        DB::table('departments')->insert(['dep_id' => 1, 'dep_code' => 'MECH', 'dep_name' => 'Mechanical']);
        DB::table('statuses')->insert([
            ['status_id' => 'inprog', 'status_title' => 'In Progress', 'status_color' => 'info'],
            ['status_id' => 'cmp', 'status_title' => 'Completed', 'status_color' => 'success'],
        ]);

        $this->equipment = Equipment::factory()->equipment()->create(['eqm_name' => 'Forklift 3']);
        $this->workOrder = WorkOrder::query()->forceCreate([
            'wo_no' => 'WOM261209001',
            'wo_eqm_id' => $this->equipment->eqm_id,
            'wo_dep_id' => 1,
            'wo_status_id' => 'cmp',
            'wo_closed_dt' => now(),
            'wo_desc' => 'Check the mast chain',
            'wo_created_dt' => now(),
        ]);

        Filament::setCurrentPanel('admin');
    }

    public function test_a_manager_gets_the_form_in_the_browser_with_the_print_dialog_ready(): void
    {
        $response = $this->actingAs($this->user('manager'))->get(route('work-orders.print', $this->workOrder));

        $response->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('inline', (string) $response->headers->get('content-disposition'));
        $this->assertStringContainsString('WOM261209001.pdf', (string) $response->headers->get('content-disposition'));
        $this->assertStringContainsString($this->printCommand(), (string) $response->getContent());
    }

    public function test_the_exported_file_does_not_open_a_print_dialog(): void
    {
        $this->assertStringNotContainsString($this->printCommand(), app(WorkOrderPrintForm::class)->pdf($this->workOrder)->output());
    }

    /** The start of the script as the PDF stores it (UTF-16). */
    private function printCommand(): string
    {
        return mb_convert_encoding('this.print', 'UTF-16BE', 'UTF-8');
    }

    public function test_only_managers_who_may_view_the_work_order_can_preview_it(): void
    {
        $url = route('work-orders.print', $this->workOrder);

        $this->get($url)->assertForbidden();
        $this->actingAs($this->user('technician'))->get($url)->assertForbidden();
        $this->actingAs($this->user('manager', departmentId: 2))->get($url)->assertForbidden();
        $this->actingAs($this->user('manager', active: false))->get($url)->assertForbidden();
    }

    public function test_the_work_order_page_has_a_preview_button_that_opens_a_new_tab(): void
    {
        $this->actingAs($this->user('manager'));

        Livewire::test(ViewWorkOrder::class, ['record' => $this->workOrder->wo_id])
            ->assertActionVisible('previewWorkOrder')
            ->assertActionHasUrl('previewWorkOrder', route('work-orders.print', $this->workOrder))
            ->assertActionShouldOpenUrlInNewTab('previewWorkOrder');
    }

    public function test_the_equipments_work_order_page_has_the_preview_button_too(): void
    {
        // The equipment pages need more permissions than this test sets up; a super admin passes them all.
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
        $manager = $this->user('manager');
        $manager->assignRole('super_admin');
        $this->actingAs($manager);

        Livewire::test(EquipmentViewWorkOrder::class, ['record' => $this->workOrder->wo_id, 'parentRecord' => $this->equipment])
            ->assertActionVisible('previewWorkOrder');
    }

    public function test_preview_and_export_wait_until_the_work_order_is_completed_and_closed(): void
    {
        $this->actingAs($this->user('manager'));

        foreach (['pndwor', 'inprog', 'pca', 'rca', 'cnc', 'rej'] as $status) {
            $this->workOrder->forceFill(['wo_status_id' => $status])->save();

            Livewire::test(ViewWorkOrder::class, ['record' => $this->workOrder->wo_id])
                ->assertActionHidden('previewWorkOrder')
                ->assertActionHidden('exportPdf');
            // Typing the preview's address does not get around it.
            $this->get(route('work-orders.print', $this->workOrder))->assertForbidden();
        }

        $this->workOrder->forceFill(['wo_status_id' => 'cmp'])->save();

        Livewire::test(ViewWorkOrder::class, ['record' => $this->workOrder->wo_id])
            ->assertActionVisible('previewWorkOrder')
            ->assertActionVisible('exportPdf');
    }

    private function user(string $role, int $departmentId = 1, bool $active = true): AppUser
    {
        $user = AppUser::create(['user_fname' => ucfirst($role), 'user_lname' => 'Cruz', 'user_dep_id' => $departmentId, 'is_active' => $active]);
        $user->assignRole($role);

        return $user;
    }
}
