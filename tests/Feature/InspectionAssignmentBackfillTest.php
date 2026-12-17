<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The migration that moves inspections into EMS keeps what exists: the technicians and verifiers written as emails on
 * old inspections become real assignments, and each role gets its default ticks without losing what it already had.
 */
class InspectionAssignmentBackfillTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_17_092156_add_inspection_workflow_to_maintenance_inspections.php';

    protected function setUp(): void
    {
        parent::setUp();

        (require base_path('database/migrations/2026_04_24_054941_create_permission_tables.php'))->up();

        Schema::create('app_users', function (Blueprint $table): void {
            $table->id('user_id');
            $table->string('user_email')->nullable();
        });

        (require base_path('database/migrations/2026_10_19_162850_create_maintenance_and_aims_inspection_tables.php'))->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_emails_on_existing_inspections_become_assignments(): void
    {
        $tech = DB::table('app_users')->insertGetId(['user_email' => 'Tech@Example.com']);
        $second = DB::table('app_users')->insertGetId(['user_email' => 'second@example.com']);
        $verifier = DB::table('app_users')->insertGetId(['user_email' => 'verifier@example.com']);

        $inspection = DB::table('maintenance_inspections')->insertGetId([
            'inspection_no' => 'INM261201AAAA',
            'status' => 'Completed',
            'technicians' => 'tech@example.com , second@example.com, gone@example.com',
            'verifiers' => 'VERIFIER@example.com',
        ]);
        $withoutPeople = DB::table('maintenance_inspections')->insertGetId(['inspection_no' => 'INM261201BBBB', 'status' => 'Cancelled']);

        (require base_path(self::MIGRATION))->up();

        $this->assertEqualsCanonicalizing(
            [[$tech, 'technician'], [$second, 'technician'], [$verifier, 'verifier']],
            DB::table('maintenance_inspection_assignments')->where('maintenance_inspection_id', $inspection)->get()->map(fn ($row): array => [$row->user_id, $row->role])->all(),
            'a person who is no longer a user is skipped, the text on the inspection stays as history',
        );
        $this->assertSame(0, DB::table('maintenance_inspection_assignments')->where('maintenance_inspection_id', $withoutPeople)->count());
        $this->assertSame('tech@example.com , second@example.com, gone@example.com', DB::table('maintenance_inspections')->where('id', $inspection)->value('technicians'));
    }

    public function test_each_role_gets_its_default_ticks_and_keeps_what_it_had(): void
    {
        foreach (['manager', 'technician', 'verifier', 'asset_admin', 'asset_manager', 'execom'] as $role) {
            Role::create(['name' => $role, 'guard_name' => 'web']);
        }

        Role::findByName('execom')->givePermissionTo(Permission::create(['name' => 'ViewAny:MaintenanceInspectionResource', 'guard_name' => 'web']));

        (require base_path(self::MIGRATION))->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $ticks = fn (string $role): array => Role::findByName($role)->permissions->pluck('name')->map(fn (string $name): string => str_replace(':MaintenanceInspectionResource', '', $name))->sort()->values()->all();

        $this->assertSame(['Approve', 'Cancel', 'Create', 'View', 'ViewAny', 'ViewDepartment'], $ticks('manager'));
        $this->assertSame(['Answer', 'View', 'ViewAny'], $ticks('technician'));
        $this->assertSame(['Verify', 'View', 'ViewAny'], $ticks('verifier'));
        $this->assertSame(['Request', 'View', 'ViewAny'], $ticks('asset_admin'));
        $this->assertSame(['Request', 'View', 'ViewAny'], $ticks('asset_manager'));
        $this->assertSame(['ViewAny', 'ViewDepartment'], $ticks('execom'), 'a role that could already list inspections keeps seeing its department');
    }

    public function test_running_it_does_not_break_when_a_role_is_missing(): void
    {
        (require base_path(self::MIGRATION))->up();

        $this->assertSame(9, Permission::query()->where('name', 'like', '%:MaintenanceInspectionResource')->count());
    }
}
