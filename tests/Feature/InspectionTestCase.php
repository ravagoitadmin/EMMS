<?php

namespace Tests\Feature;

use App\Enums\LifecycleStatus;
use App\Models\AppUser;
use App\Models\InspectionChecklist;
use App\Models\InspectionChecklistItem;
use App\Models\MaintenanceInspection;
use App\Services\Inspections\InspectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A small EMS in memory for the inspection tests: departments, people with their roles (and the default ticks), a
 * checklist and a piece of equipment.
 */
abstract class InspectionTestCase extends TestCase
{
    protected AppUser $manager;

    protected AppUser $technician;

    protected AppUser $otherTechnician;

    protected AppUser $verifier;

    protected AppUser $assetAdmin;

    protected InspectionManager $inspections;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);
        Mail::fake();
        Queue::fake();
        Http::preventStrayRequests();

        (require base_path('database/migrations/2026_04_24_054941_create_permission_tables.php'))->up();
        (require base_path('database/migrations/2026_10_09_090035_create_notifications_table.php'))->up();

        Schema::create('departments', function (Blueprint $table): void {
            $table->id('dep_id');
            $table->string('dep_code');
            $table->string('dep_name');
            $table->boolean('is_maintenance')->default(false);
        });

        Schema::create('app_users', function (Blueprint $table): void {
            $table->id('user_id');
            $table->string('user_fname')->nullable();
            $table->string('user_lname')->nullable();
            $table->string('user_email')->nullable();
            $table->string('password')->nullable();
            $table->unsignedBigInteger('user_dep_id')->nullable();
            $table->boolean('is_active')->default(true);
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
            $table->string('lifecycle_status_id')->nullable();
            $table->string('eqm_name')->nullable();
            $table->string('eqm_prc_code')->nullable();
        });

        (require base_path('database/migrations/2026_10_19_162850_create_maintenance_and_aims_inspection_tables.php'))->up();
        (require base_path('database/migrations/2026_12_03_085650_create_inspection_checklists_tables.php'))->up();
        (require base_path('database/migrations/2026_12_03_085653_make_maintenance_inspections_live.php'))->up();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['super_admin', 'manager', 'technician', 'verifier', 'asset_admin', 'asset_manager'] as $role) {
            Role::create(['name' => $role, 'guard_name' => 'web']);
        }

        (require base_path('database/migrations/2026_12_17_092156_add_inspection_workflow_to_maintenance_inspections.php'))->up();

        $mech = DB::table('departments')->insertGetId(['dep_code' => 'MECH', 'dep_name' => 'Mechanical', 'is_maintenance' => true]);
        $elec = DB::table('departments')->insertGetId(['dep_code' => 'ELEC', 'dep_name' => 'Electrical', 'is_maintenance' => true]);
        $it = DB::table('departments')->insertGetId(['dep_code' => 'IT', 'dep_name' => 'IT', 'is_maintenance' => false]);

        $equipmentType = DB::table('asset_types')->insertGetId(['code' => 'EQM', 'name' => 'Equipment']);
        DB::table('equipment_units')->insert(['eqm_id' => 5, 'asset_type_id' => $equipmentType, 'eqm_name' => 'Forklift 1', 'eqm_prc_code' => 'FL-1', 'lifecycle_status_id' => LifecycleStatus::Idle->value]);

        $this->manager = $this->makeUser($mech, 'manager', 'manager@example.com');
        $this->technician = $this->makeUser($mech, 'technician', 'tech@example.com');
        $this->otherTechnician = $this->makeUser($mech, 'technician', 'tech2@example.com');
        $this->verifier = $this->makeUser($mech, 'verifier', 'verifier@example.com');
        $this->assetAdmin = $this->makeUser($it, 'asset_admin', 'admin@example.com');
        $this->makeUser($elec, 'manager', 'elec.manager@example.com');

        $checklist = InspectionChecklist::factory()->create(['appsheet_id' => 'chk00001', 'name' => 'FORKLIFT POI', 'department_code' => 'MECH']);
        InspectionChecklistItem::factory()->create(['inspection_checklist_id' => $checklist->id, 'appsheet_id' => 'item0001', 'name' => 'ENGINE - Oil level', 'sort_order' => 1]);
        InspectionChecklistItem::factory()->create(['inspection_checklist_id' => $checklist->id, 'appsheet_id' => 'item0002', 'name' => 'CAB - Horn', 'sort_order' => 2]);

        $this->inspections = app(InspectionManager::class);
    }

    protected function makeUser(int $departmentId, string $role, string $email): AppUser
    {
        $user = AppUser::create(['user_fname' => ucfirst($role), 'user_lname' => 'User', 'user_email' => $email, 'user_dep_id' => $departmentId, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function create(array $overrides = []): MaintenanceInspection
    {
        return $this->inspections->create($overrides + [
            'department_code' => 'MECH',
            'equipment_id' => 5,
            'inspection_checklist_id' => InspectionChecklist::query()->value('id'),
            'technician_emails' => ['tech@example.com'],
            'verifier_emails' => ['verifier@example.com'],
            'note' => 'Before the night shift',
        ], $this->manager);
    }

    /**
     * @return array<int, array{result: string, remarks: ?string}>
     */
    protected function allPassed(MaintenanceInspection $inspection): array
    {
        return $inspection->items->mapWithKeys(fn ($item): array => [$item->id => ['result' => 'Passed', 'remarks' => null]])->all();
    }

    protected function submitted(bool $withVerifier = true): MaintenanceInspection
    {
        $inspection = $this->create(['verifier_emails' => $withVerifier ? ['verifier@example.com'] : []]);
        Mail::fake();

        return $this->inspections->submit($inspection, $this->technician, $this->allPassed($inspection), 'All good', null);
    }
}
