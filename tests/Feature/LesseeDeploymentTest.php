<?php

namespace Tests\Feature;

use App\Filament\Resources\Equipment\Pages\ViewEquipment;
use App\Filament\Resources\Lessees\LesseeResource;
use App\Filament\Resources\Lessees\Pages\ManageLessees;
use App\Models\Action as ModelsAction;
use App\Models\AppUser;
use App\Models\AssetType;
use App\Models\Equipment;
use App\Models\Lessee;
use App\Models\LifecycleLog;
use App\Models\Location;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use ReflectionMethod;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Deploying a unit records which company it was deployed to, and the lessee list is managed from its own menu.
 */
class LesseeDeploymentTest extends TestCase
{
    private AppUser $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);

        (require base_path('database/migrations/2026_04_24_054941_create_permission_tables.php'))->up();

        DatabaseSchema::create('app_users', function (Blueprint $table): void {
            $table->id('user_id');
            $table->string('user_fname')->nullable();
            $table->string('user_lname')->nullable();
            $table->string('user_email')->nullable();
            $table->unsignedBigInteger('user_dep_id')->nullable();
            $table->boolean('is_active')->default(true);
        });

        DatabaseSchema::create('asset_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 10)->unique();
            $table->string('name')->unique();
        });

        DatabaseSchema::create('locations', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('parent_id')->nullable();
        });

        DatabaseSchema::create('equipment_units', function (Blueprint $table): void {
            $table->id('eqm_id');
            $table->foreignId('asset_type_id')->nullable()->constrained('asset_types');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->string('lifecycle_status_id')->default('idle');
            $table->unsignedBigInteger('eqm_eqmm_id')->nullable();
            $table->string('eqm_name');
            $table->string('eqm_prc_code')->nullable()->unique();
        });

        DatabaseSchema::create('lifecycle_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->string('action_id');
            $table->string('status_id');
            $table->unsignedBigInteger('deploy_to_loc_id')->nullable();
            $table->string('deploy_to_loc_name')->nullable();
            $table->unsignedBigInteger('allocate_to_equipment_id')->nullable();
            $table->string('allocate_to_equipment_name')->nullable();
            $table->text('remarks')->nullable();
            $table->unsignedBigInteger('performed_by')->nullable();
            $table->string('performed_by_name')->nullable();
            $table->timestamp('logged_at');
        });

        DatabaseSchema::table('lifecycle_logs', function (Blueprint $table): void {
            $table->unsignedBigInteger('lessee_id')->nullable();
            $table->string('lessee_name')->nullable();
        });

        DatabaseSchema::create('asset_edit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->json('changes');
            $table->unsignedBigInteger('performed_by')->nullable();
            $table->timestamp('logged_at');
        });

        DatabaseSchema::create('lessees', function (Blueprint $table): void {
            $table->id();
            $table->string('appsheet_id')->nullable();
            $table->string('company_name')->unique();
            $table->string('contact_person')->nullable();
            $table->string('contact_number', 50)->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DatabaseSchema::create('actions', function (Blueprint $table): void {
            $table->string('a_id')->primary();
            $table->string('a_present_tense')->nullable();
            $table->string('a_past_tense')->nullable();
            $table->string('a_icon')->nullable();
        });

        DatabaseSchema::create('statuses', function (Blueprint $table): void {
            $table->string('status_id')->primary();
            $table->string('status_title')->nullable();
            $table->string('status_color')->nullable();
            $table->string('status_icon')->nullable();
        });

        DB::table('actions')->insert(['a_id' => 'dep', 'a_present_tense' => 'Deploy', 'a_past_tense' => 'Deployed', 'a_icon' => 'heroicon-o-truck']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        AssetType::flushIdCache();

        $this->user = AppUser::create(['user_fname' => 'Alma', 'user_lname' => 'Admin', 'user_email' => 'alma@example.test', 'user_dep_id' => 1, 'is_active' => true]);
        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        AssetType::flushIdCache();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function deploy(Equipment $asset, array $data): void
    {
        $page = new ViewEquipment;
        $page->record = $asset;

        (new ReflectionMethod($page, 'saveLifecycleTransition'))->invoke(
            $page,
            ModelsAction::query()->findOrFail('dep'),
            'dep',
            $data,
        );
    }

    private function grant(string ...$abilities): void
    {
        foreach ($abilities as $ability) {
            $this->user->givePermissionTo(Permission::findOrCreate("{$ability}:LesseeResource", 'web'));
        }

        $this->user->refresh();
    }

    public function test_the_deployment_log_keeps_the_lessee_and_its_name(): void
    {
        $unit = Equipment::factory()->equipment()->create(['lifecycle_status_id' => 'idle']);
        $site = Location::create(['name' => 'Subic Site']);
        $lessee = Lessee::factory()->create(['company_name' => 'Acme Builders']);

        $this->deploy($unit, ['location_id' => $site->id, 'lessee_id' => $lessee->id]);

        $log = LifecycleLog::query()->where('asset_id', $unit->eqm_id)->sole();
        $this->assertSame($lessee->id, $log->lessee_id);
        $this->assertSame('Acme Builders', $log->lessee_name);

        $lessee->update(['company_name' => 'Acme Builders Inc.']);
        $this->assertSame('Acme Builders', $log->fresh()->lessee_name);
    }

    public function test_a_log_without_a_lessee_has_none(): void
    {
        $unit = Equipment::factory()->equipment()->create(['lifecycle_status_id' => 'idle']);

        $this->deploy($unit, ['location_id' => Location::create(['name' => 'Yard'])->id]);

        $log = LifecycleLog::query()->sole();
        $this->assertNull($log->lessee_id);
        $this->assertNull($log->lessee_name);
    }

    public function test_a_lessee_that_was_used_cannot_be_deleted_but_an_unused_one_can(): void
    {
        $this->grant('Delete');
        $used = Lessee::factory()->create();
        $unused = Lessee::factory()->create();
        $unit = Equipment::factory()->equipment()->create(['lifecycle_status_id' => 'idle']);

        $this->deploy($unit, ['location_id' => Location::create(['name' => 'Site'])->id, 'lessee_id' => $used->id]);

        $this->assertFalse($this->user->can('delete', $used));
        $this->assertTrue($this->user->can('delete', $unused));
    }

    public function test_the_lessee_list_starts_empty_and_a_lessee_needs_only_a_company_name(): void
    {
        $this->grant('ViewAny', 'View', 'Create', 'Update', 'Delete');
        $this->assertSame(0, Lessee::query()->count());

        Filament::setCurrentPanel('admin');

        Livewire::test(ManageLessees::class)
            ->callAction('create', ['company_name' => ''])
            ->assertHasActionErrors(['company_name' => 'required']);

        Livewire::test(ManageLessees::class)
            ->callAction('create', ['company_name' => 'Solo Corp'])
            ->assertHasNoActionErrors();

        $this->assertSame('Solo Corp', Lessee::query()->sole()->company_name);
    }

    public function test_the_lessee_company_name_must_be_unique(): void
    {
        $this->grant('ViewAny', 'View', 'Create', 'Update', 'Delete');
        Lessee::factory()->create(['company_name' => 'Acme']);

        Filament::setCurrentPanel('admin');

        Livewire::test(ManageLessees::class)
            ->callAction('create', ['company_name' => 'Acme'])
            ->assertHasActionErrors(['company_name']);
    }

    public function test_a_user_without_the_permission_cannot_open_the_lessee_list(): void
    {
        $this->assertFalse(LesseeResource::canViewAny());

        $this->grant('ViewAny');

        $this->assertTrue(LesseeResource::canViewAny());
    }

    public function test_the_unit_shows_the_lessee_of_its_latest_deployment_only_while_deployed(): void
    {
        $unit = Equipment::factory()->equipment()->create(['lifecycle_status_id' => 'idle']);
        $site = Location::create(['name' => 'Subic Site']);
        $first = Lessee::factory()->create(['company_name' => 'First Co']);
        $second = Lessee::factory()->create(['company_name' => 'Second Co']);

        $this->assertNull($unit->currentLesseeName());

        $this->deploy($unit, ['location_id' => $site->id, 'lessee_id' => $first->id]);
        LifecycleLog::query()->where('asset_id', $unit->eqm_id)->update(['logged_at' => now()->subDays(5)]);
        $unit->update(['lifecycle_status_id' => 'idle']);
        $this->deploy($unit->refresh(), ['location_id' => $site->id, 'lessee_id' => $second->id]);

        $this->assertSame('Second Co', $unit->refresh()->currentLesseeName());

        $unit->update(['lifecycle_status_id' => 'idle']);
        $this->assertNull($unit->currentLesseeName());
    }

    public function test_the_lessee_fields_check_the_lessees_table_even_inside_the_deploy_form_of_a_unit(): void
    {
        Lessee::factory()->create(['company_name' => 'Taken Corp']);
        $unit = Equipment::factory()->equipment()->create();
        Filament::setCurrentPanel('admin');
        $this->grant('ViewAny', 'Create');

        $schema = Schema::make(Livewire::test(ManageLessees::class)->instance())
            ->components(LesseeResource::fields())
            ->model($unit)
            ->statePath('data');
        $rules = $schema->getValidationRules();

        $this->assertTrue(Validator::make(['data' => ['company_name' => ' taken  CORP ']], $rules)->fails());
        $this->assertTrue(Validator::make(['data' => ['company_name' => 'New Corp']], $rules)->passes());
    }

    public function test_the_same_company_with_other_capitals_or_spaces_is_refused(): void
    {
        $this->grant('ViewAny', 'View', 'Create', 'Update');
        Lessee::factory()->create(['company_name' => 'Acme Corp']);
        Filament::setCurrentPanel('admin');

        foreach (['Acme Corp', 'ACME CORP', '  acme   corp '] as $name) {
            Livewire::test(ManageLessees::class)
                ->callAction('create', ['company_name' => $name])
                ->assertHasActionErrors(['company_name']);
        }

        $this->assertSame(1, Lessee::query()->count());
    }

    public function test_renaming_a_lessee_to_another_lessees_name_is_refused(): void
    {
        $this->grant('ViewAny', 'View', 'Create', 'Update');
        Lessee::factory()->create(['company_name' => 'Acme Corp']);
        $other = Lessee::factory()->create(['company_name' => 'Other Corp']);
        Filament::setCurrentPanel('admin');

        Livewire::test(ManageLessees::class)
            ->callAction(TestAction::make('edit')->table($other), ['company_name' => 'acme corp'])
            ->assertHasActionErrors(['company_name']);

        $this->assertSame('Other Corp', $other->fresh()->company_name);
    }

    public function test_company_names_are_saved_tidy(): void
    {
        $lessee = Lessee::factory()->create(['company_name' => '  Acme    Builders  ']);

        $this->assertSame('Acme Builders', $lessee->fresh()->company_name);
    }

    public function test_editing_a_lessee_ignores_its_own_name(): void
    {
        $this->grant('ViewAny', 'View', 'Create', 'Update');
        $lessee = Lessee::factory()->create(['company_name' => 'Acme']);
        Filament::setCurrentPanel('admin');

        Livewire::test(ManageLessees::class)
            ->callAction(TestAction::make('edit')->table($lessee), ['company_name' => 'Acme', 'contact_person' => 'New Person'])
            ->assertHasNoActionErrors();

        $this->assertSame('New Person', $lessee->fresh()->contact_person);
    }
}
