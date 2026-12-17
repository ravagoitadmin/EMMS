<?php

namespace Tests\Feature;

use App\Enums\LifecycleStatus;
use App\Filament\Resources\MaintenanceInspections\Pages\CreateMaintenanceInspection;
use App\Filament\Resources\MaintenanceInspections\Pages\ViewMaintenanceInspection;
use App\Filament\Resources\MaintenanceInspections\Schemas\MaintenanceInspectionForm;
use App\Models\AppUser;
use App\Models\InspectionChecklist;
use App\Models\InspectionChecklistItem;
use App\Models\MaintenanceInspection;
use App\Services\Inspections\InspectionManager;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InspectionCreateAndCancelTest extends TestCase
{
    private int $mechId;

    private int $elecId;

    private int $itId;

    private AppUser $manager;

    private AppUser $technician;

    private InspectionChecklist $checklist;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);
        Mail::fake();
        Queue::fake();

        (require base_path('database/migrations/2026_04_24_054941_create_permission_tables.php'))->up();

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

        $this->mechId = DB::table('departments')->insertGetId(['dep_code' => 'MECH', 'dep_name' => 'Mechanical', 'is_maintenance' => true]);
        $this->elecId = DB::table('departments')->insertGetId(['dep_code' => 'ELEC', 'dep_name' => 'Electrical', 'is_maintenance' => true]);
        $this->itId = DB::table('departments')->insertGetId(['dep_code' => 'IT', 'dep_name' => 'Information Technology', 'is_maintenance' => false]);

        $equipmentType = DB::table('asset_types')->insertGetId(['code' => 'EQM', 'name' => 'Equipment']);
        $accessoryType = DB::table('asset_types')->insertGetId(['code' => 'ACC', 'name' => 'Accessory']);
        DB::table('asset_types')->insert(['code' => 'SRVV', 'name' => 'Service Vehicle']);
        DB::table('equipment_units')->insert([
            ['eqm_id' => 5, 'asset_type_id' => $equipmentType, 'eqm_name' => 'Forklift 1', 'eqm_prc_code' => 'FL-1', 'lifecycle_status_id' => LifecycleStatus::Idle->value],
            ['eqm_id' => 6, 'asset_type_id' => $accessoryType, 'eqm_name' => 'Battery', 'eqm_prc_code' => 'BT-1', 'lifecycle_status_id' => LifecycleStatus::Idle->value],
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['super_admin', 'manager', 'technician', 'asset_admin'] as $role) {
            Role::create(['name' => $role, 'guard_name' => 'web']);
        }
        (require base_path('database/migrations/2026_12_03_085656_add_verifier_role.php'))->up();
        (require base_path('database/migrations/2026_12_17_092156_add_inspection_workflow_to_maintenance_inspections.php'))->up();

        $this->manager = $this->makeUser($this->mechId, 'manager', 'manager@example.com');
        $this->technician = $this->makeUser($this->mechId, 'technician', 'tech@example.com');
        $this->makeUser($this->mechId, 'verifier', 'verifier@example.com');

        $this->checklist = InspectionChecklist::factory()->create(['appsheet_id' => 'chk00001', 'name' => 'FORKLIFT POI']);
        InspectionChecklistItem::factory()->create(['inspection_checklist_id' => $this->checklist->id, 'appsheet_id' => 'item0001', 'name' => 'Brakes', 'sort_order' => 1]);
        InspectionChecklistItem::factory()->create(['inspection_checklist_id' => $this->checklist->id, 'appsheet_id' => 'item0002', 'name' => 'Horn', 'sort_order' => 2]);

        Http::preventStrayRequests();
        Filament::setCurrentPanel('admin');
    }

    private function makeUser(?int $departmentId, string $role, ?string $email = null, bool $active = true): AppUser
    {
        $user = AppUser::create([
            'user_fname' => fake()->firstName(),
            'user_lname' => fake()->lastName(),
            'user_email' => $email ?? fake()->unique()->safeEmail(),
            'user_dep_id' => $departmentId,
            'is_active' => $active,
        ]);

        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function data(array $overrides = []): array
    {
        return array_merge([
            'department_code' => 'MECH',
            'equipment_id' => 5,
            'inspection_checklist_id' => $this->checklist->id,
            'technician_emails' => ['tech@example.com'],
            'verifier_emails' => ['verifier@example.com'],
            'note' => '  Check before the night shift  ',
        ], $overrides);
    }

    private function createInspection(): MaintenanceInspection
    {
        return app(InspectionManager::class)->create($this->data(), $this->manager)->refresh();
    }

    public function test_numbers_have_no_dashes_and_end_in_four_random_characters(): void
    {
        $manager = app(InspectionManager::class);

        $this->assertMatchesRegularExpression('/^INE261201[A-HJ-NP-Z2-9]{4}$/', $manager->nextNumber('ELEC', CarbonImmutable::parse('2026-12-01')));
        $this->assertMatchesRegularExpression('/^INM261202[A-HJ-NP-Z2-9]{4}$/', $manager->nextNumber('MECH', CarbonImmutable::parse('2026-12-02')));

        $numbers = collect(range(1, 50))->map(fn (): string => $manager->nextNumber('MECH', CarbonImmutable::parse('2026-12-02')));
        $this->assertGreaterThan(1, $numbers->unique()->count(), 'the ending is random');
        $this->assertTrue($numbers->every(fn (string $number): bool => ! str_contains($number, '-')));
    }

    public function test_inspections_created_the_same_day_get_different_numbers(): void
    {
        Queue::fake();

        $first = app(InspectionManager::class)->create($this->data(), $this->manager);
        $second = app(InspectionManager::class)->create($this->data(), $this->manager);

        $this->assertNotSame($first->inspection_no, $second->inspection_no);
    }

    public function test_the_equipment_checklist_and_people_must_belong_to_the_department(): void
    {
        $otherChecklist = InspectionChecklist::factory()->create(['department_code' => 'ELEC']);
        InspectionChecklistItem::factory()->create(['inspection_checklist_id' => $otherChecklist->id]);
        $emptyChecklist = InspectionChecklist::factory()->create();
        $this->makeUser($this->elecId, 'technician', 'elec-tech@example.com');
        $this->makeUser($this->mechId, 'technician', 'gone@example.com', active: false);

        $cases = [
            'accessory instead of equipment' => [['equipment_id' => 6], 'equipment_id'],
            'unknown equipment' => [['equipment_id' => 999], 'equipment_id'],
            'checklist of another department' => [['inspection_checklist_id' => $otherChecklist->id], 'inspection_checklist_id'],
            'checklist without items' => [['inspection_checklist_id' => $emptyChecklist->id], 'inspection_checklist_id'],
            'technician of another department' => [['technician_emails' => ['elec-tech@example.com']], 'technician_emails'],
            'inactive technician' => [['technician_emails' => ['gone@example.com']], 'technician_emails'],
            'one valid and one unknown technician' => [['technician_emails' => ['tech@example.com', 'nobody@example.com']], 'technician_emails'],
            'a technician as verifier' => [['verifier_emails' => ['tech@example.com']], 'verifier_emails'],
            'one valid and one unknown verifier' => [['verifier_emails' => ['verifier@example.com', 'nobody@example.com']], 'verifier_emails'],
            'no technician' => [['technician_emails' => []], 'technician_emails'],
        ];

        foreach ($cases as $label => [$overrides, $field]) {
            try {
                app(InspectionManager::class)->create($this->data($overrides), $this->manager);
                $this->fail("{$label} should be refused");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors(), $label);
            }
        }

        $this->assertSame(0, MaintenanceInspection::query()->count());
    }

    public function test_only_deployed_available_or_under_maintenance_equipment_can_be_inspected(): void
    {
        $allowed = [LifecycleStatus::Deployed, LifecycleStatus::TripIn, LifecycleStatus::Idle, LifecycleStatus::UnderMaintenance];

        foreach (LifecycleStatus::cases() as $status) {
            DB::table('equipment_units')->where('eqm_id', 5)->update(['lifecycle_status_id' => $status->value]);

            try {
                app(InspectionManager::class)->create($this->data(), $this->manager);
                $this->assertContains($status, $allowed, "{$status->label()} should be refused");
            } catch (ValidationException $exception) {
                $this->assertNotContains($status, $allowed, "{$status->label()} should be allowed");
                $this->assertArrayHasKey('equipment_id', $exception->errors());
            }
        }

        DB::table('equipment_units')->where('eqm_id', 5)->update(['lifecycle_status_id' => null]);
        $this->expectException(ValidationException::class);
        app(InspectionManager::class)->create($this->data(), $this->manager);
    }

    public function test_a_service_vehicle_can_be_inspected(): void
    {
        Queue::fake();
        DB::table('equipment_units')->insert(['eqm_id' => 9, 'asset_type_id' => 3, 'eqm_name' => 'Pickup 1', 'eqm_prc_code' => 'SV-1', 'lifecycle_status_id' => LifecycleStatus::Deployed->value]);

        $inspection = app(InspectionManager::class)->create($this->data(['equipment_id' => 9]), $this->manager);

        $this->assertSame('SV-1', $inspection->equipment_prc_code);
    }

    public function test_a_manager_cannot_create_for_another_department_or_a_non_maintenance_department(): void
    {
        foreach ([
            'other department' => [$this->manager, 'ELEC'],
            'manager in IT' => [$this->makeUser($this->itId, 'manager'), 'IT'],
            'technician' => [$this->technician, 'MECH'],
        ] as $label => [$user, $department]) {
            try {
                app(InspectionManager::class)->create($this->data(['department_code' => $department]), $user);
                $this->fail("{$label} should be refused");
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, MaintenanceInspection::query()->count());
    }

    public function test_the_create_page_saves_through_the_inspection_manager(): void
    {
        $this->actingAs($this->manager);

        Livewire::test(CreateMaintenanceInspection::class)
            ->fillForm([
                'equipment_id' => 5,
                'inspection_checklist_id' => $this->checklist->id,
                'technician_emails' => ['tech@example.com'],
                'verifier_emails' => ['verifier@example.com'],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $inspection = MaintenanceInspection::query()->sole();
        $this->assertSame('MECH', $inspection->department_code);
        $this->assertSame($this->manager->user_id, $inspection->created_by);
        $this->assertSame(MaintenanceInspection::CODE_PENDING_TECH, $inspection->status_code);
        $this->assertSame(2, $inspection->assignments()->count());
    }

    public function test_the_equipment_field_lists_the_first_15_inspectable_assets_with_asset_code_and_name(): void
    {
        foreach (range(1, 20) as $number) {
            DB::table('equipment_units')->insert([
                'asset_type_id' => 1,
                'eqm_name' => "Truck {$number}",
                'eqm_prc_code' => sprintf('TR-%02d', $number),
                'lifecycle_status_id' => LifecycleStatus::Deployed->value,
            ]);
        }
        DB::table('equipment_units')->insert([
            ['asset_type_id' => 1, 'eqm_name' => 'Old Truck', 'eqm_prc_code' => 'AA-00', 'lifecycle_status_id' => LifecycleStatus::Retired->value],
            ['asset_type_id' => 1, 'eqm_name' => 'Scrapped Truck', 'eqm_prc_code' => 'AA-01', 'lifecycle_status_id' => LifecycleStatus::Disposed->value],
            ['asset_type_id' => 3, 'eqm_name' => 'Pickup 1', 'eqm_prc_code' => 'AA-02', 'lifecycle_status_id' => LifecycleStatus::Idle->value],
            ['asset_type_id' => 2, 'eqm_name' => 'Spare Tyre', 'eqm_prc_code' => 'AA-03', 'lifecycle_status_id' => LifecycleStatus::Idle->value],
        ]);

        $options = MaintenanceInspectionForm::equipmentOptions(limit: 15);

        $this->assertCount(15, $options);
        $this->assertSame('AA-02 – Pickup 1', array_values($options)[0], 'service vehicles are offered; sorted by asset code');
        $this->assertSame('FL-1 – Forklift 1', $options[5], 'shown as "code – name"');
        $this->assertNotContains('AA-00 – Old Truck', $options, 'retired equipment is not offered');
        $this->assertNotContains('AA-01 – Scrapped Truck', $options, 'disposed equipment is not offered');
        $this->assertNotContains('AA-03 – Spare Tyre', $options, 'accessories are not offered');
        $this->assertNotContains('BT-1 – Battery', $options, 'accessories are not offered');

        $this->actingAs($this->manager);
        Livewire::test(CreateMaintenanceInspection::class)
            ->assertFormFieldExists('equipment_id', fn (Select $field): bool => $field->getOptions() === $options);
    }

    public function test_assets_that_cannot_be_inspected_are_never_offered_and_are_refused_when_submitted_anyway(): void
    {
        Queue::fake();
        DB::table('equipment_units')->insert([
            ['eqm_id' => 20, 'asset_type_id' => 1, 'eqm_name' => 'Hidden Retired', 'eqm_prc_code' => 'HX-1', 'lifecycle_status_id' => LifecycleStatus::Retired->value],
            ['eqm_id' => 21, 'asset_type_id' => 1, 'eqm_name' => 'Hidden Disposed', 'eqm_prc_code' => 'HX-2', 'lifecycle_status_id' => LifecycleStatus::Disposed->value],
            ['eqm_id' => 22, 'asset_type_id' => 2, 'eqm_name' => 'Hidden Accessory', 'eqm_prc_code' => 'HX-3', 'lifecycle_status_id' => LifecycleStatus::Idle->value],
            ['eqm_id' => 23, 'asset_type_id' => 1, 'eqm_name' => 'Hidden No Status', 'eqm_prc_code' => 'HX-4', 'lifecycle_status_id' => null],
        ]);

        $this->assertSame([], MaintenanceInspectionForm::equipmentOptions('HX'), 'searching does not find them');
        $this->assertSame([], MaintenanceInspectionForm::equipmentOptions('Hidden'));

        $this->actingAs($this->manager);

        foreach ([20, 21, 22, 23] as $hiddenId) {
            Livewire::test(CreateMaintenanceInspection::class)
                ->assertFormFieldExists('equipment_id', fn (Select $field): bool => ! array_key_exists($hiddenId, $field->getOptions()))
                // A request crafted by hand with the id of a hidden asset.
                ->fillForm([
                    'equipment_id' => $hiddenId,
                    'inspection_checklist_id' => $this->checklist->id,
                    'technician_emails' => ['tech@example.com'],
                    'verifier_emails' => ['verifier@example.com'],
                ])
                ->call('create')
                ->assertHasFormErrors(['equipment_id']);
        }

        $this->assertSame(0, MaintenanceInspection::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_the_equipment_search_finds_by_asset_code_or_name_beyond_the_first_15(): void
    {
        foreach (range(1, 20) as $number) {
            DB::table('equipment_units')->insert(['asset_type_id' => 1, 'eqm_name' => "Truck {$number}", 'eqm_prc_code' => sprintf('TR-%02d', $number), 'lifecycle_status_id' => LifecycleStatus::Idle->value]);
        }

        $this->assertSame(['TR-20 – Truck 20'], array_values(MaintenanceInspectionForm::equipmentOptions('TR-20')));
        $this->assertSame(['FL-1 – Forklift 1'], array_values(MaintenanceInspectionForm::equipmentOptions('forklift')));
    }

    public function test_verifiers_are_optional(): void
    {
        Queue::fake();

        $withoutKey = $this->data();
        unset($withoutKey['verifier_emails']);

        foreach (['empty list' => $this->data(['verifier_emails' => []]), 'not given' => $withoutKey, 'null' => $this->data(['verifier_emails' => null])] as $label => $data) {
            $inspection = app(InspectionManager::class)->create($data, $this->manager);

            $this->assertNull($inspection->verifiers, $label);
            $this->assertSame([], $inspection->verifierEmails(), $label);
        }

        $this->assertSame(3, MaintenanceInspection::query()->count());
    }

    public function test_the_create_page_saves_without_verifiers(): void
    {
        Queue::fake();
        $this->actingAs($this->manager);

        Livewire::test(CreateMaintenanceInspection::class)
            ->fillForm([
                'equipment_id' => 5,
                'inspection_checklist_id' => $this->checklist->id,
                'technician_emails' => ['tech@example.com'],
                'verifier_emails' => [],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame([], MaintenanceInspection::query()->sole()->verifierEmails());
    }

    public function test_a_technician_cannot_open_the_create_page(): void
    {
        $this->actingAs($this->technician);

        Livewire::test(CreateMaintenanceInspection::class)->assertForbidden();
    }

    public function test_a_closed_inspection_cannot_be_cancelled_and_a_reason_is_required(): void
    {
        $inspection = $this->createInspection();

        try {
            app(InspectionManager::class)->cancel($inspection, '   ', $this->manager);
            $this->fail('a blank reason should be refused');
        } catch (ValidationException) {
            $this->assertFalse($inspection->fresh()->isClosed());
        }

        $completed = MaintenanceInspection::factory()->create(['status_code' => MaintenanceInspection::CODE_COMPLETED]);

        $this->expectException(ValidationException::class);

        app(InspectionManager::class)->cancel($completed, 'Too late', $this->manager);
    }

    public function test_a_manager_of_another_department_cannot_cancel(): void
    {
        $inspection = $this->createInspection();
        $elecManager = $this->makeUser($this->elecId, 'manager');

        $this->assertFalse($elecManager->can('cancel', $inspection));

        $this->expectException(AuthorizationException::class);

        app(InspectionManager::class)->cancel($inspection, 'Not mine', $elecManager);
    }

    public function test_the_cancel_action_on_the_view_page(): void
    {
        $inspection = $this->createInspection();
        $this->actingAs($this->manager);

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertActionVisible('cancelInspection')
            ->callAction('cancelInspection', ['remarks' => 'Duplicate request'])
            ->assertHasNoFormErrors()
            ->assertNotified('Inspection cancelled');

        $this->assertTrue($inspection->fresh()->isCancelled());

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertActionHidden('cancelInspection');
    }

    public function test_the_cancel_action_requires_a_reason_and_is_hidden_from_technicians(): void
    {
        $inspection = $this->createInspection();

        $this->actingAs($this->manager);
        Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->callAction('cancelInspection', ['remarks' => ''])
            ->assertHasFormErrors(['remarks' => 'required']);

        $this->assertFalse($inspection->fresh()->isClosed());
        $this->assertFalse($this->technician->can('cancel', $inspection));
    }
}
