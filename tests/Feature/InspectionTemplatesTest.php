<?php

namespace Tests\Feature;

use App\Filament\Resources\InspectionChecklists\Pages\CreateInspectionChecklist;
use App\Filament\Resources\InspectionChecklists\Pages\EditInspectionChecklist;
use App\Filament\Resources\InspectionChecklists\Pages\ListInspectionChecklists;
use App\Models\AppUser;
use App\Models\InspectionChecklist;
use App\Models\InspectionChecklistItem;
use App\Models\MaintenanceInspection;
use App\Services\Google\GoogleSheetReader;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Fakes\FakeGoogleSheetReader;
use Tests\TestCase;

/**
 * The checklist templates of maintenance inspections, kept in EMS only (nothing is sent to AppSheet).
 */
class InspectionTemplatesTest extends TestCase
{
    private int $mechId;

    private int $elecId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);

        (require base_path('database/migrations/2026_04_24_054941_create_permission_tables.php'))->up();
        (require base_path('database/migrations/2026_06_18_144211_add_display_name_to_roles_table.php'))->up();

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
            $table->unsignedBigInteger('user_dep_id')->nullable();
            $table->boolean('is_active')->default(true);
        });

        Schema::create('equipment_units', function (Blueprint $table): void {
            $table->id('eqm_id');
            $table->string('eqm_name')->nullable();
            $table->string('eqm_prc_code')->nullable();
        });

        (require base_path('database/migrations/2026_10_19_162850_create_maintenance_and_aims_inspection_tables.php'))->up();
        (require base_path('database/migrations/2026_12_03_085650_create_inspection_checklists_tables.php'))->up();
        (require base_path('database/migrations/2026_12_03_085653_make_maintenance_inspections_live.php'))->up();

        $this->mechId = DB::table('departments')->insertGetId(['dep_code' => 'MECH', 'dep_name' => 'Mechanical', 'is_maintenance' => true]);
        $this->elecId = DB::table('departments')->insertGetId(['dep_code' => 'ELEC', 'dep_name' => 'Electrical', 'is_maintenance' => true]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['super_admin', 'manager', 'technician'] as $role) {
            Role::create(['name' => $role, 'guard_name' => 'web']);
        }

        Http::preventStrayRequests();
        Filament::setCurrentPanel('admin');
    }

    /**
     * @param  list<string>  $roles
     */
    private function makeUser(?int $departmentId, array $roles, ?string $email = null, bool $active = true, string $firstName = 'Juan', string $lastName = 'Cruz'): AppUser
    {
        $user = AppUser::create([
            'user_fname' => $firstName,
            'user_lname' => $lastName,
            'user_email' => $email ?? fake()->unique()->safeEmail(),
            'user_dep_id' => $departmentId,
            'is_active' => $active,
        ]);

        $user->assignRole($roles);

        return $user;
    }

    private function checklist(string $department = 'MECH'): InspectionChecklist
    {
        $checklist = InspectionChecklist::factory()->create(['appsheet_id' => 'chk00001', 'name' => 'FORKLIFT POI', 'department_code' => $department]);
        InspectionChecklistItem::factory()->create(['inspection_checklist_id' => $checklist->id, 'appsheet_id' => 'item0001', 'name' => 'Brakes', 'sort_order' => 1]);
        InspectionChecklistItem::factory()->create(['inspection_checklist_id' => $checklist->id, 'appsheet_id' => 'item0002', 'name' => 'Horn', 'sort_order' => 2]);

        return $checklist;
    }

    public function test_a_manager_creates_a_template_for_their_own_department(): void
    {
        Repeater::fake();
        $this->actingAs($this->makeUser($this->mechId, ['manager']));

        Livewire::test(CreateInspectionChecklist::class)
            ->fillForm([
                'name' => 'Crane POI',
                'type' => 'poi',
                'department_code' => 'ELEC',
                'items' => [['name' => 'Hook'], ['name' => 'Wire rope']],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $checklist = InspectionChecklist::query()->sole();
        $this->assertSame('MECH', $checklist->department_code, 'a manager cannot pick another department');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $checklist->appsheet_id);
        $this->assertSame(['Hook', 'Wire rope'], $checklist->items()->orderBy('sort_order')->pluck('name')->all());
    }

    public function test_managers_see_and_change_only_their_own_departments_templates(): void
    {
        $mech = $this->checklist();
        $elec = InspectionChecklist::factory()->create(['department_code' => 'ELEC']);
        $manager = $this->makeUser($this->mechId, ['manager']);
        $superAdmin = $this->makeUser(null, ['super_admin']);
        $technician = $this->makeUser($this->mechId, ['technician']);

        $this->actingAs($manager);
        Livewire::test(ListInspectionChecklists::class)
            ->assertCanSeeTableRecords([$mech])
            ->assertCanNotSeeTableRecords([$elec]);

        $this->assertTrue(Gate::forUser($manager)->allows('update', $mech));
        $this->assertFalse(Gate::forUser($manager)->allows('update', $elec));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('update', $elec));
        $this->assertFalse(Gate::forUser($technician)->allows('viewAny', InspectionChecklist::class));
        $this->assertFalse(Gate::forUser($technician)->allows('create', InspectionChecklist::class));
    }

    public function test_a_template_an_inspection_was_made_from_cannot_be_deleted(): void
    {
        $checklist = $this->checklist();
        $manager = $this->makeUser($this->mechId, ['manager']);

        $this->assertTrue(Gate::forUser($manager)->allows('delete', $checklist));

        MaintenanceInspection::factory()->create(['inspection_checklist_id' => $checklist->id]);

        $this->assertFalse(Gate::forUser($manager)->allows('delete', $checklist->fresh()));
    }

    public function test_deleting_an_unused_template_removes_it_and_its_items(): void
    {
        $checklist = $this->checklist();
        $this->actingAs($this->makeUser($this->mechId, ['manager']));

        Livewire::test(EditInspectionChecklist::class, ['record' => $checklist->id])
            ->callAction(DeleteAction::class);

        $this->assertSame(0, InspectionChecklist::query()->count());
        $this->assertSame(0, InspectionChecklistItem::query()->count());
    }

    public function test_the_import_previews_then_copies_the_sheets_templates_keeping_their_ids_and_order(): void
    {
        $this->app->instance(GoogleSheetReader::class, new FakeGoogleSheetReader([
            'checklists' => [
                ['chk_id' => 'c1', 'chk_name' => 'FORKLIFT POI', 'chk_type' => 'poi', 'chk_dep_code' => 'mech'],
                ['chk_id' => 'c2', 'chk_name' => 'CRANE PM', 'chk_type' => 'weird', 'chk_dep_code' => 'ELEC'],
                ['chk_id' => null, 'chk_name' => 'No id', 'chk_type' => 'poi', 'chk_dep_code' => 'MECH'],
            ],
            'checklist_items' => [
                ['chki_id' => 'i2', 'chki_name' => 'Horn', 'chki_chk_id' => 'c1'],
                ['chki_id' => 'i1', 'chki_name' => 'Brakes', 'chki_chk_id' => 'c1'],
                ['chki_id' => 'i3', 'chki_name' => 'Hook', 'chki_chk_id' => 'c2'],
            ],
        ]));

        $this->artisan('inspections:import-checklists')
            ->expectsOutputToContain('Preview only')
            ->expectsOutputToContain('1 row(s) without id')
            ->assertSuccessful();
        $this->assertSame(0, InspectionChecklist::query()->count());

        $this->artisan('inspections:import-checklists', ['--execute' => true])->assertSuccessful();
        $this->artisan('inspections:import-checklists', ['--execute' => true])->assertSuccessful();

        $forklift = InspectionChecklist::query()->where('appsheet_id', 'c1')->sole();
        $this->assertSame('MECH', $forklift->department_code);
        $this->assertSame(['i2', 'i1'], $forklift->items()->orderBy('sort_order')->pluck('appsheet_id')->all());
        $this->assertSame('poi', InspectionChecklist::query()->where('appsheet_id', 'c2')->value('type'), 'an unknown type falls back to poi');
        $this->assertSame(2, InspectionChecklist::query()->count());
        $this->assertSame(3, InspectionChecklistItem::query()->count());
    }

    public function test_the_checklist_migration_can_run_again_after_stopping_halfway(): void
    {
        Schema::table('inspection_checklist_items', fn (Blueprint $table) => $table->dropIndex('checklist_items_order_index'));

        (require base_path('database/migrations/2026_12_03_085650_create_inspection_checklists_tables.php'))->up();

        $this->assertTrue(Schema::hasIndex('inspection_checklist_items', 'checklist_items_order_index'));
        $this->assertTrue(Schema::hasTable('inspection_checklists'));
    }
}
