<?php

namespace Tests\Feature;

use App\Filament\Resources\Equipment\Pages\ViewEquipment;
use App\Filament\Resources\Equipment\RelationManagers\RequestorWorkOrdersRelationManager;
use App\Filament\Resources\RequestorWorkOrders\Pages\CreateRequestorWorkOrder;
use App\Models\AppUser;
use App\Models\AssetType;
use App\Models\Equipment;
use App\Models\WorkOrder;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Work orders entered late (at night, on weekends and holidays) keep the date and time they were really requested,
 * and work order numbers have no dashes.
 */
class WorkOrderRequestedDateTest extends TestCase
{
    private Equipment $equipment;

    private AppUser $requestor;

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
            $table->boolean('is_maintenance')->default(false);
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
            $table->string('lifecycle_status_id')->nullable();
            $table->string('eqm_name');
            $table->string('eqm_prc_code')->nullable()->unique();
        });

        Schema::create('statuses', function (Blueprint $table): void {
            $table->string('status_id')->primary();
            $table->string('status_title');
        });

        Schema::create('actions', function (Blueprint $table): void {
            $table->string('a_id')->primary();
            $table->string('a_past_tense')->nullable();
        });

        Schema::create('priorities', function (Blueprint $table): void {
            $table->id('prio_id');
            $table->string('prio_name');
        });

        Schema::create('work_orders', function (Blueprint $table): void {
            $table->id('wo_id');
            $table->string('wo_no')->unique();
            $table->unsignedBigInteger('wo_eqm_id');
            $table->unsignedBigInteger('wo_dep_id')->nullable();
            $table->unsignedBigInteger('wo_prio_id')->nullable();
            $table->unsignedBigInteger('wo_mt_id')->nullable();
            $table->string('wo_title')->nullable();
            $table->string('wo_status_id')->nullable();
            $table->text('wo_req_desc')->nullable();
            $table->text('wo_desc')->nullable();
            $table->text('wo_attachments')->nullable();
            $table->unsignedBigInteger('wo_created_by')->nullable();
            $table->dateTime('wo_created_dt')->nullable();
            $table->dateTime('wo_closed_dt')->nullable();
        });

        (require base_path('database/migrations/2026_12_04_084149_add_requested_date_to_work_orders_table.php'))->up();
        (require base_path('database/migrations/2026_12_23_090000_make_work_order_requested_date_only.php'))->up();

        Schema::create('work_order_logs', function (Blueprint $table): void {
            $table->id('wol_id');
            $table->unsignedBigInteger('wol_wo_id');
            $table->string('wol_a_id')->nullable();
            $table->string('wol_status_id')->nullable();
            $table->string('wol_a_log')->nullable();
            $table->string('wol_status_log')->nullable();
            $table->unsignedBigInteger('wol_by')->nullable();
            $table->dateTime('wol_dt')->nullable();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        AssetType::flushIdCache();

        DB::table('departments')->insert([
            ['dep_id' => 1, 'dep_code' => 'MECH', 'dep_name' => 'Mechanical', 'is_maintenance' => true],
            ['dep_id' => 2, 'dep_code' => 'OPS', 'dep_name' => 'Operations', 'is_maintenance' => false],
        ]);
        DB::table('statuses')->insert(['status_id' => 'pndwor', 'status_title' => 'Pending']);
        DB::table('actions')->insert(['a_id' => 'create', 'a_past_tense' => 'Created']);
        DB::table('priorities')->insert(['prio_id' => 1, 'prio_name' => 'High']);

        $this->equipment = Equipment::factory()->equipment()->create();

        $role = Role::create(['name' => 'requestor', 'guard_name' => 'web']);
        foreach (['ViewAny', 'View', 'Create'] as $ability) {
            $role->givePermissionTo(Permission::create(['name' => "{$ability}:RequestorWorkOrderResource", 'guard_name' => 'web']));
        }

        $this->requestor = AppUser::create(['user_fname' => 'Ana', 'user_lname' => 'Reyes', 'user_email' => 'ana@example.com', 'user_dep_id' => 2, 'is_active' => true]);
        $this->requestor->assignRole('requestor');

        Filament::setCurrentPanel('admin');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function submit(array $overrides = []): Testable
    {
        $this->actingAs($this->requestor);

        return Livewire::test(CreateRequestorWorkOrder::class)
            ->fillForm([
                'wo_eqm_id' => $this->equipment->eqm_id,
                'wo_dep_id' => 1,
                'wo_prio_id' => 1,
                'wo_req_desc' => 'Hydraulic hose leaking',
                ...$overrides,
            ])
            ->call('create');
    }

    public function test_a_work_order_entered_late_keeps_when_it_was_really_requested(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:15:00'));

        $this->submit(['wo_requested_dt' => '2026-12-05'])->assertHasNoFormErrors();

        $workOrder = WorkOrder::query()->sole();
        $this->assertSame('2026-12-05', DB::table('work_orders')->value('wo_requested_dt'));
        $this->assertSame('date', Schema::getColumnType('work_orders', 'wo_requested_dt'));
        $this->assertSame('2026-12-07 08:15', $workOrder->wo_created_dt->format('Y-m-d H:i'));
        $this->assertTrue($workOrder->wasEnteredLate());
    }

    public function test_the_requested_date_is_empty_and_left_empty_means_the_day_submitted(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:15:00'));
        $this->actingAs($this->requestor);

        Livewire::test(CreateRequestorWorkOrder::class)->assertSchemaStateSet(['wo_requested_dt' => null]);

        $this->submit(['wo_requested_dt' => null])->assertHasNoFormErrors();

        $workOrder = WorkOrder::query()->sole();
        $this->assertSame('2026-12-07', $workOrder->wo_requested_dt->format('Y-m-d'));
        $this->assertFalse($workOrder->wasEnteredLate());
    }

    public function test_any_earlier_date_is_accepted_but_not_a_future_one(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:15:00'));

        $this->submit(['wo_requested_dt' => '2026-12-08'])->assertHasFormErrors(['wo_requested_dt']);
        $this->assertSame(0, WorkOrder::query()->count());

        $this->submit(['wo_requested_dt' => '2024-01-15'])->assertHasNoFormErrors();
        $this->assertSame('2024-01-15', WorkOrder::query()->sole()->wo_requested_dt->format('Y-m-d'));
    }

    public function test_the_backend_refuses_a_future_requested_time(): void
    {
        $now = CarbonImmutable::parse('2026-12-07 08:15:00');

        $this->assertSame('2026-12-01 10:00', WorkOrder::requestedAt('2026-12-01 10:00', $now)->format('Y-m-d H:i'));
        $this->assertSame($now, WorkOrder::requestedAt(null, $now));

        $this->expectException(ValidationException::class);
        WorkOrder::requestedAt('2026-12-08 08:00', $now);
    }

    public function test_work_order_numbers_follow_the_date_requested_and_continue_that_dates_count(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:15:00'));

        // Requested on the 5th: one numbered before the dashes were dropped, and one entered two days later.
        WorkOrder::query()->forceCreate(['wo_no' => 'WO-MECH-261205001', 'wo_eqm_id' => $this->equipment->eqm_id, 'wo_dep_id' => 1, 'wo_created_dt' => '2026-12-05 09:00:00']);
        WorkOrder::query()->forceCreate(['wo_no' => 'WOM261205002', 'wo_eqm_id' => $this->equipment->eqm_id, 'wo_dep_id' => 1, 'wo_requested_dt' => '2026-12-05 10:00:00', 'wo_created_dt' => now()]);

        $this->submit(['wo_requested_dt' => '2026-12-05'])->assertHasNoFormErrors();
        $this->assertSame('WOM261205003', WorkOrder::query()->latest('wo_id')->value('wo_no'));

        // Those entered today but requested earlier do not use up today's count.
        $this->submit()->assertHasNoFormErrors();
        $this->assertSame('WOM261207001', WorkOrder::query()->latest('wo_id')->value('wo_no'));
    }

    public function test_departments_with_the_same_first_letter_never_get_the_same_number(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:15:00'));
        DB::table('departments')->insert(['dep_id' => 3, 'dep_code' => 'MAINT', 'dep_name' => 'Maintenance', 'is_maintenance' => true]);

        WorkOrder::query()->forceCreate(['wo_no' => WorkOrder::nextNumber(1, now()), 'wo_eqm_id' => $this->equipment->eqm_id, 'wo_dep_id' => 1, 'wo_created_dt' => now()]);

        $this->assertSame('WOM261207001', WorkOrder::query()->value('wo_no'));
        $this->assertSame('WOM261207002', WorkOrder::nextNumber(3, now()));
    }

    public function test_a_late_request_made_from_the_equipment_page_is_numbered_by_its_date_requested(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:15:00'));
        $this->actingAs($this->requestor);

        Livewire::test(RequestorWorkOrdersRelationManager::class, ['ownerRecord' => $this->equipment, 'pageClass' => ViewEquipment::class])
            ->callAction(TestAction::make('create')->table(), [
                'wo_eqm_id' => $this->equipment->eqm_id,
                'wo_dep_id' => 1,
                'wo_prio_id' => 1,
                'wo_title' => 'Hose leak',
                'wo_req_desc' => 'Hydraulic hose leaking',
                'wo_requested_dt' => '2026-12-05',
            ])
            ->assertHasNoFormErrors();

        $this->assertSame('WOM261205001', WorkOrder::query()->sole()->wo_no);
    }

    public function test_a_file_path_sent_instead_of_an_upload_is_dropped(): void
    {
        $this->submit(['wo_attachments' => ['someone-elses/payslip.pdf']])->assertHasNoFormErrors();

        $this->assertEmpty(WorkOrder::query()->sole()->wo_attachments);
    }

    public function test_existing_work_orders_get_their_entry_time_as_the_requested_time(): void
    {
        (require base_path('database/migrations/2026_12_04_084149_add_requested_date_to_work_orders_table.php'))->down();
        DB::table('work_orders')->insert(['wo_no' => 'WO-MECH-1', 'wo_eqm_id' => $this->equipment->eqm_id, 'wo_created_dt' => '2026-11-02 14:30:00']);

        (require base_path('database/migrations/2026_12_04_084149_add_requested_date_to_work_orders_table.php'))->up();
        (require base_path('database/migrations/2026_12_23_090000_make_work_order_requested_date_only.php'))->up();

        $this->assertSame('2026-11-02 14:30:00', DB::table('work_orders')->value('wo_requested_dt'));
    }
}
