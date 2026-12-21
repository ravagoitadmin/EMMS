<?php

namespace Tests\Feature;

use App\Enums\LifecycleStatus;
use App\Models\AppUser;
use App\Models\AssetMovement;
use App\Models\Department;
use App\Models\Equipment;
use App\Models\LifecycleLog;
use App\Models\Location;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The tables, statuses, permissions and helpers shared by the Trip In and Trip Out tests.
 */
abstract class TripStatusTestCase extends AssetMovementTestCase
{
    protected Location $otherYard;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('lifecycle_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->string('action_id');
            $table->string('status_id');
            $table->string('previous_status_id')->nullable();
            $table->unsignedBigInteger('deploy_to_loc_id')->nullable();
            $table->string('deploy_to_loc_name')->nullable();
            $table->unsignedBigInteger('lessee_id')->nullable();
            $table->string('lessee_name')->nullable();
            $table->unsignedBigInteger('allocate_to_equipment_id')->nullable();
            $table->string('allocate_to_equipment_name')->nullable();
            $table->text('remarks')->nullable();
            $table->unsignedBigInteger('performed_by')->nullable();
            $table->string('performed_by_name')->nullable();
            $table->timestamp('logged_at');
        });

        Schema::create('actions', function (Blueprint $table): void {
            $table->string('a_id')->primary();
            $table->string('a_present_tense')->nullable();
            $table->string('a_past_tense')->nullable();
            $table->string('a_icon')->nullable();
        });

        Schema::create('asset_edit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->json('changes');
            $table->unsignedBigInteger('performed_by')->nullable();
            $table->timestamp('logged_at');
        });

        // The unit page lists the unit's tags.
        Schema::create('equipment_categories', function (Blueprint $table): void {
            $table->id('eqmc_id');
            $table->string('eqmc_name')->nullable();
        });

        Schema::create('equipment_unit_category', function (Blueprint $table): void {
            $table->unsignedBigInteger('eqm_id');
            $table->unsignedBigInteger('eqmc_id');
        });

        Schema::create('statuses', function (Blueprint $table): void {
            $table->string('status_id')->primary();
            $table->string('status_title')->nullable();
            $table->string('status_color')->nullable();
            $table->string('status_icon')->nullable();
        });

        Schema::create('departments', function (Blueprint $table): void {
            $table->id('dep_id');
            $table->string('dep_code');
            $table->string('dep_name');
            $table->boolean('is_maintenance')->default(false);
        });

        Schema::create('lessees', function (Blueprint $table): void {
            $table->id();
            $table->string('appsheet_id')->nullable();
            $table->string('company_name');
            $table->string('contact_person')->nullable();
            $table->string('contact_number')->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        // The Trip In status, its actions and permissions come from the migrations themselves.
        foreach (['super_admin', 'asset_admin', 'asset_manager', 'manager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        (require base_path('database/migrations/2026_12_10_150437_add_trip_in_and_trip_out_lifecycle_statuses.php'))->up();
        (require base_path('database/migrations/2026_12_10_150439_add_trip_in_and_trip_out_permissions_to_equipment.php'))->up();

        Department::query()->insert(['dep_code' => 'MECH', 'dep_name' => 'Mechanical', 'is_maintenance' => true]);

        $this->otherYard = Location::create(['name' => 'Navotas']);
        config(['asset_movements.available_yard_ids' => [$this->yard->id]]);
    }

    protected function unit(string $status): Equipment
    {
        return Equipment::factory()->equipment()->create(['lifecycle_status_id' => $status, 'location_id' => $this->otherYard->id]);
    }

    protected function deployedAt(Equipment $unit, string $when): void
    {
        LifecycleLog::query()->create([
            'asset_id' => $unit->eqm_id,
            'action_id' => 'dep',
            'status_id' => 'dep',
            'deploy_to_loc_id' => $this->otherYard->id,
            'logged_at' => Carbon::parse($when),
        ]);
    }

    protected function timeInTrip(Equipment $unit, string $timeIn, ?int $yardId = null): AssetMovement
    {
        return AssetMovement::query()->create([
            'asset_id' => $unit->eqm_id,
            'time_out' => Carbon::parse($timeIn)->subDay(),
            'time_in' => Carbon::parse($timeIn),
            'yard_in_id' => $yardId ?? $this->yard->id,
        ]);
    }

    protected function assetAdmin(): AppUser
    {
        $user = $this->makeUser('Ana', 'Admin');
        $user->assignRole('asset_admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    /**
     * @param  list<string>  $extraPermissions
     */
    protected function actingAsPageUser(array $extraPermissions = []): void
    {
        // The page reads the labels of every lifecycle action.
        foreach (LifecycleStatus::cases() as $status) {
            DB::table('actions')->insertOrIgnore(['a_id' => $status->actionId(), 'a_present_tense' => $status->label(), 'a_past_tense' => $status->label()]);
        }

        // A manager-view user (only the Work Orders and Arrival Reports tabs) keeps the page light in tests; the two
        // trip in permissions are given directly.
        $user = $this->makeUser('Mia', 'Manager');
        $user->assignRole('manager');
        foreach (['ViewAny', 'View', 'ViewEquipmentList', 'VerifyTripIn', 'RejectTripIn'] as $ability) {
            $user->givePermissionTo(Permission::findOrCreate("{$ability}:EquipmentResource", 'web'));
        }
        foreach (['ViewAny', 'View', 'Create'] as $ability) {
            $user->givePermissionTo(Permission::findOrCreate("{$ability}:ArrivalReportResource", 'web'));
        }
        foreach ($extraPermissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($user->refresh());
        Filament::setCurrentPanel('admin');
        Filament::setCurrentResourceConfigurationKey('equipment');
    }
}
