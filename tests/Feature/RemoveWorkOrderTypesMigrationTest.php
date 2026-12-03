<?php

namespace Tests\Feature;

use App\Models\WorkOrder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RemoveWorkOrderTypesMigrationTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_03_085449_remove_work_order_types_and_unlink_inspections_from_work_orders.php';

    protected function setUp(): void
    {
        parent::setUp();

        (require base_path('database/migrations/2026_04_24_054941_create_permission_tables.php'))->up();

        Schema::create('departments', function (Blueprint $table): void {
            $table->id('dep_id');
            $table->string('dep_code');
            $table->string('dep_name');
        });

        Schema::create('equipment_units', function (Blueprint $table): void {
            $table->id('eqm_id');
            $table->string('eqm_prc_code')->nullable();
        });

        Schema::create('inspection_items', function (Blueprint $table): void {
            $table->id();
        });

        Schema::create('work_order_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('type')->unique();
        });

        Schema::create('work_orders', function (Blueprint $table): void {
            $table->id('wo_id');
            $table->string('wo_no')->nullable()->unique();
            $table->foreignId('wo_insi_id')->nullable()->constrained('inspection_items');
            $table->foreignId('wo_type_id')->nullable()->constrained('work_order_types')->restrictOnDelete();
        });

        (require base_path('database/migrations/2026_10_19_162850_create_maintenance_and_aims_inspection_tables.php'))->up();
        (require base_path('database/migrations/2026_10_20_084131_add_work_order_no_to_maintenance_inspections_table.php'))->up();

        DB::table('work_order_types')->insert(['id' => 1, 'code' => 'IN', 'type' => 'Inspection']);
        DB::table('work_orders')->insert(['wo_no' => 'WO-MECH-1', 'wo_type_id' => 1]);
        DB::table('permissions')->insert([
            ['name' => 'ViewAny:WorkOrderTypeResource', 'guard_name' => 'web'],
            ['name' => 'ViewAny:WorkOrderResource', 'guard_name' => 'web'],
        ]);
    }

    public function test_it_removes_the_type_the_inspection_link_and_their_permissions_and_keeps_the_work_orders(): void
    {
        (require base_path(self::MIGRATION))->up();

        $this->assertFalse(Schema::hasTable('work_order_types'));
        $this->assertFalse(Schema::hasColumn('work_orders', 'wo_type_id'));
        $this->assertFalse(Schema::hasColumn('work_orders', 'wo_insi_id'));
        $this->assertFalse(Schema::hasColumn('maintenance_inspections', 'work_order_no'));
        $this->assertSame(['WO-MECH-1'], DB::table('work_orders')->pluck('wo_no')->all());
        $this->assertSame(['ViewAny:WorkOrderResource'], DB::table('permissions')->pluck('name')->all());
    }

    public function test_it_can_run_twice_and_be_rolled_back(): void
    {
        $migration = require base_path(self::MIGRATION);

        $migration->up();
        $migration->up();
        $migration->down();

        $this->assertSame(['IN', 'INST', 'REP'], DB::table('work_order_types')->orderBy('id')->pluck('code')->all());
        $this->assertTrue(Schema::hasColumn('work_orders', 'wo_type_id'));
        $this->assertTrue(Schema::hasColumn('work_orders', 'wo_insi_id'));
        $this->assertTrue(Schema::hasColumn('maintenance_inspections', 'work_order_no'));
    }

    public function test_work_orders_have_no_type_or_inspection_any_more(): void
    {
        $fillable = (new WorkOrder)->getFillable();

        $this->assertNotContains('wo_type_id', $fillable);
        $this->assertNotContains('wo_insi_id', $fillable);
        $this->assertFalse(method_exists(WorkOrder::class, 'type'));
        $this->assertFalse(class_exists('App\\Models\\WorkOrderType'));
        $this->assertFalse(class_exists('App\\Filament\\Resources\\WorkOrderTypes\\WorkOrderTypeResource'));
    }
}
