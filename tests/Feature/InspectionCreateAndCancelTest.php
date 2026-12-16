<?php

namespace Tests\Feature;

use App\Enums\LifecycleStatus;
use App\Filament\Resources\MaintenanceInspections\Pages\CreateMaintenanceInspection;
use App\Filament\Resources\MaintenanceInspections\Pages\ViewMaintenanceInspection;
use App\Filament\Resources\MaintenanceInspections\Schemas\MaintenanceInspectionForm;
use App\Jobs\PushInspectionToAppSheet;
use App\Mail\InspectionActionRequiredMail;
use App\Models\AppUser;
use App\Models\InspectionChecklist;
use App\Models\InspectionChecklistItem;
use App\Models\MaintenanceInspection;
use App\Services\AppSheet\AppSheetClient;
use App\Services\AppSheet\AppSheetException;
use App\Services\Inspections\AppSheetInspectionPusher;
use App\Services\Inspections\InspectionManager;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InspectionCreateAndCancelTest extends TestCase
{
    private const API = 'https://api.appsheet.com/api/v2/apps/test-app/tables/*';

    private int $mechId;

    private int $elecId;

    private int $itId;

    private AppUser $manager;

    private AppUser $technician;

    private InspectionChecklist $checklist;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'activitylog.enabled' => false,
            'services.appsheet.enabled' => true,
            'services.appsheet.app_id' => 'test-app',
            'services.appsheet.access_key' => 'secret-key',
            'services.appsheet.base_url' => 'https://api.appsheet.com/api/v2',
            'services.appsheet.ems_adds_items' => true,
            'services.appsheet.ems_adds_logs' => true,
            'services.appsheet.app_url' => 'https://appsheet.test/start/abc',
        ]);
        Mail::fake();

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

    /**
     * An inspection waiting to be sent. It is saved while sending is off, so the job that runs on the sync queue
     * leaves it waiting; afterwards the queue is faked unless the test needs jobs to run.
     */
    private function createInspection(bool $fakeQueueAfter = true): MaintenanceInspection
    {
        config(['services.appsheet.enabled' => false]);
        $inspection = app(InspectionManager::class)->create($this->data(), $this->manager);
        config(['services.appsheet.enabled' => true]);

        if ($fakeQueueAfter) {
            Queue::fake();
        }

        return $inspection->refresh();
    }

    private function runPush(MaintenanceInspection $inspection): void
    {
        (new PushInspectionToAppSheet($inspection->id))->handle(app(AppSheetClient::class), app(AppSheetInspectionPusher::class));
    }

    /**
     * AppSheet as an empty app: Find returns no rows, Add / Edit echo the rows.
     */
    private function fakeEmptyAppSheet(): void
    {
        Http::fake([self::API => fn (Request $request) => Http::response(
            $request['Action'] === 'Find' ? [] : ['Rows' => $request['Rows']],
        )]);
    }

    /**
     * @return list<string> "Action table" of every call, in order
     */
    private function calls(): array
    {
        return Http::recorded()->map(fn (array $pair): string => $pair[0]['Action'].' '.basename(dirname($pair[0]->url()))
        )->all();
    }

    public function test_a_manager_creates_an_inspection_with_its_items_and_a_created_log_and_it_is_queued_for_appsheet(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:05:00'));
        Queue::fake();

        $inspection = app(InspectionManager::class)->create($this->data(), $this->manager);

        $this->assertMatchesRegularExpression('/^INM261201[A-HJ-NP-Z2-9]{4}$/', $inspection->inspection_no);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $inspection->appsheet_id);
        $this->assertSame(MaintenanceInspection::STATUS_PENDING_TECH, $inspection->status);
        $this->assertSame(MaintenanceInspection::CODE_PENDING_TECH, $inspection->status_code);
        $this->assertSame(MaintenanceInspection::PUSH_PENDING, $inspection->push_state);
        $this->assertSame('Forklift 1', $inspection->equipment_name);
        $this->assertSame('FL-1', $inspection->equipment_prc_code);
        $this->assertSame('FORKLIFT POI', $inspection->checklist_name);
        $this->assertSame('manager@example.com', $inspection->requested_by);
        $this->assertSame('Check before the night shift', $inspection->asset_admin_manager_note);
        $this->assertSame(['tech@example.com'], $inspection->technicianEmails());
        $this->assertSame(['verifier@example.com'], $inspection->verifierEmails());
        $this->assertFalse($inspection->isClosed());

        $this->assertSame(['Brakes', 'Horn'], $inspection->items()->pluck('task')->all());
        $this->assertSame(2, $inspection->items()->whereNotNull('appsheet_id')->count());
        $this->assertSame(['Created'], $inspection->logs()->pluck('action')->all());

        Queue::assertPushed(PushInspectionToAppSheet::class, fn (PushInspectionToAppSheet $job): bool => $job->inspectionId === $inspection->id);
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
        Queue::fake();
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
        Queue::assertPushed(PushInspectionToAppSheet::class);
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

    public function test_an_inspection_without_verifiers_is_sent_without_verifier_rows(): void
    {
        config(['services.appsheet.enabled' => false]);
        $inspection = app(InspectionManager::class)->create($this->data(['verifier_emails' => []]), $this->manager);
        config(['services.appsheet.enabled' => true]);
        $this->fakeEmptyAppSheet();

        $this->runPush($inspection->refresh());

        $this->assertNotContains('Add insp_verifiers', $this->calls());
        $this->assertNotContains('Find insp_verifiers', $this->calls());
        $add = Http::recorded()->first(fn (array $pair): bool => $pair[0]['Action'] === 'Add')[0];
        $this->assertSame('', $add['Rows'][0]['insp_manager_verifiers']);
        $this->assertSame(MaintenanceInspection::PUSH_SENT, $inspection->fresh()->push_state);
    }

    public function test_a_technician_cannot_open_the_create_page(): void
    {
        $this->actingAs($this->technician);

        Livewire::test(CreateMaintenanceInspection::class)->assertForbidden();
    }

    public function test_cancelling_marks_it_cancelled_logs_the_reason_and_queues_the_update(): void
    {
        $inspection = $this->createInspection();

        app(InspectionManager::class)->cancel($inspection, '  Unit sold  ', $this->manager);

        $inspection->refresh();
        $this->assertSame(MaintenanceInspection::STATUS_CANCELLED, $inspection->status);
        $this->assertSame(MaintenanceInspection::CODE_CANCELLED, $inspection->status_code);
        $this->assertSame('Unit sold', $inspection->cancel_remarks);
        $this->assertNotNull($inspection->closed_at);
        $this->assertSame(MaintenanceInspection::PUSH_PENDING, $inspection->push_state);
        $this->assertSame(['Created', 'Cancelled'], $inspection->logs()->orderBy('id')->pluck('action')->all());
        Queue::assertPushed(PushInspectionToAppSheet::class, fn (PushInspectionToAppSheet $job): bool => $job->inspectionId === $inspection->id);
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

    public function test_the_view_page_keeps_checking_until_the_inspection_is_sent(): void
    {
        $inspection = $this->createInspection();
        $inspection->forceFill(['push_state' => MaintenanceInspection::PUSH_PENDING])->save();
        $this->actingAs($this->manager);

        $page = Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertSee('Waiting to send')
            ->assertSeeHtml('wire:poll.5s="refreshAppSheetState"');

        // The queued job sends it while the page is open.
        $inspection->forceFill(['push_state' => MaintenanceInspection::PUSH_SENT])->save();

        $page->call('refreshAppSheetState')
            ->assertSee('Sent')
            ->assertDontSee('Waiting to send')
            ->assertDontSeeHtml('wire:poll.5s="refreshAppSheetState"');
    }

    public function test_the_view_page_does_not_check_again_once_sent(): void
    {
        $inspection = $this->createInspection();
        $inspection->forceFill(['push_state' => MaintenanceInspection::PUSH_SENT])->save();
        $this->actingAs($this->manager);

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertDontSeeHtml('wire:poll.5s="refreshAppSheetState"');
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

    public function test_cancelling_an_inspection_that_came_from_appsheet_sends_only_the_cancel(): void
    {
        Queue::fake();
        $inspection = MaintenanceInspection::factory()->create([
            'appsheet_id' => 'abcd1234',
            'status' => 'Pending - Tech Submission',
            'status_code' => MaintenanceInspection::CODE_PENDING_TECH,
            'closed_at' => null,
        ]);

        app(InspectionManager::class)->cancel($inspection, 'No longer needed', $this->manager);

        $this->fakeEmptyAppSheet();
        $this->runPush($inspection);

        $this->assertSame(['Edit insps', 'Find insp_logs', 'Add insp_logs'], $this->calls());
        $this->assertSame(MaintenanceInspection::PUSH_SENT, $inspection->fresh()->push_state);
    }

    public function test_the_push_adds_the_inspection_people_items_and_log_to_appsheet(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:05:00'));
        $inspection = $this->createInspection();
        $this->fakeEmptyAppSheet();

        $this->runPush($inspection);

        $this->assertSame([
            'Find insps', 'Add insps',
            'Find insp_technicians', 'Add insp_technicians',
            'Find insp_verifiers', 'Add insp_verifiers',
            'Find insp_items', 'Add insp_items',
            'Find insp_logs', 'Add insp_logs',
        ], $this->calls());

        $add = Http::recorded()->first(fn (array $pair): bool => $pair[0]['Action'] === 'Add')[0];
        $row = $add['Rows'][0];
        $this->assertSame('secret-key', $add->header('ApplicationAccessKey')[0]);
        $this->assertSame('en-US', $add['Properties']['Locale']);
        $this->assertSame('manager@example.com', $add['Properties']['RunAsUserEmail']);
        $this->assertSame($inspection->appsheet_id, $row['insp_id']);
        $this->assertSame($inspection->inspection_no, $row['insp_no']);
        $this->assertSame('pitt', $row['insp_status_id']);
        $this->assertSame('MECH', $row['insp_dep_id']);
        $this->assertSame('5', $row['insp_eqm_id']);
        $this->assertSame('chk00001', $row['insp_checklist_temp_id']);
        $this->assertArrayNotHasKey('insp_checklist_temp_items', $row, 'AppSheet computes it with an app formula and refuses a sent value');
        $this->assertSame('tech@example.com', $row['insp_manager_technicians']);
        $this->assertSame('verifier@example.com', $row['insp_manager_verifiers']);
        $this->assertSame('12/1/2026 9:05:00', $row['insp_req_at']);
        $this->assertArrayNotHasKey('insp_wo_id', $row, 'inspections have nothing to do with work orders');

        $inspection->refresh();
        $this->assertSame(MaintenanceInspection::PUSH_SENT, $inspection->push_state);
        $this->assertNotNull($inspection->appsheet_created_at);
        $this->assertSame(1, $inspection->push_attempts);
    }

    public function test_technicians_are_emailed_the_appsheet_link_once_the_inspection_is_in_appsheet(): void
    {
        $inspection = $this->createInspection();
        Mail::assertNothingQueued();
        $this->fakeEmptyAppSheet();

        $this->runPush($inspection);
        $this->runPush($inspection);

        Mail::assertQueuedCount(1);
        Mail::assertQueued(InspectionActionRequiredMail::class, function (InspectionActionRequiredMail $mail) use ($inspection): bool {
            $mail->assertHasSubject("Inspection {$inspection->inspection_no}: please do the inspection");
            $mail->assertSeeInHtml('Forklift 1');
            $mail->assertSeeInHtml('To do the inspection, click this link:');
            $mail->assertSeeInHtml('https://appsheet.test/start/abc');

            return $mail->hasTo('tech@example.com');
        });
    }

    public function test_no_inspection_email_is_sent_when_no_appsheet_link_is_set(): void
    {
        config(['services.appsheet.app_url' => null]);
        $inspection = $this->createInspection();
        $this->fakeEmptyAppSheet();

        $this->runPush($inspection);

        $this->assertSame(MaintenanceInspection::PUSH_SENT, $inspection->fresh()->push_state);
        Mail::assertNothingQueued();
    }

    public function test_a_retried_push_adds_only_what_appsheet_is_missing(): void
    {
        $inspection = $this->createInspection();
        $itemId = $inspection->items()->orderBy('sort_order')->value('appsheet_id');

        // A previous attempt got the inspection, the technician and the first item in before it failed.
        Http::fake([self::API => fn (Request $request) => match ($request['Action'].' '.basename(dirname($request->url()))) {
            'Find insps' => Http::response([['insp_id' => $inspection->appsheet_id]]),
            'Find insp_technicians' => Http::response([['inspt_technician_email' => 'TECH@example.com']]),
            'Find insp_items' => Http::response([['inspi_id' => $itemId]]),
            'Find insp_verifiers', 'Find insp_logs' => Http::response([]),
            default => Http::response(['Rows' => $request['Rows']]),
        }]);

        $this->runPush($inspection);

        $this->assertSame([
            'Find insps',
            'Find insp_technicians',
            'Find insp_verifiers', 'Add insp_verifiers',
            'Find insp_items', 'Add insp_items',
            'Find insp_logs', 'Add insp_logs',
        ], $this->calls());

        $itemsAdd = Http::recorded()->first(fn (array $pair): bool => $pair[0]['Action'] === 'Add' && str_contains($pair[0]->url(), '/insp_items/'))[0];
        $this->assertCount(1, $itemsAdd['Rows']);
        $this->assertNotSame($itemId, $itemsAdd['Rows'][0]['inspi_id']);
    }

    public function test_items_and_logs_are_left_to_appsheet_bots_when_switched_off(): void
    {
        config(['services.appsheet.ems_adds_items' => false, 'services.appsheet.ems_adds_logs' => false]);
        $inspection = $this->createInspection();
        $this->fakeEmptyAppSheet();

        $this->runPush($inspection);

        $this->assertSame(['Find insps', 'Add insps', 'Find insp_technicians', 'Add insp_technicians', 'Find insp_verifiers', 'Add insp_verifiers'], $this->calls());
    }

    public function test_a_cancel_edits_the_row_and_adds_a_log_and_never_deletes(): void
    {
        $inspection = $this->createInspection();
        $this->fakeEmptyAppSheet();
        $this->runPush($inspection);
        $sentBefore = Http::recorded()->count();

        app(InspectionManager::class)->cancel($inspection, 'Unit sold', $this->manager);
        $this->runPush($inspection);

        $cancelCalls = array_slice($this->calls(), $sentBefore);
        $this->assertSame(['Edit insps', 'Find insp_logs', 'Add insp_logs'], $cancelCalls);

        $edit = Http::recorded()->first(fn (array $pair): bool => $pair[0]['Action'] === 'Edit')[0];
        $this->assertSame([['insp_id' => $inspection->appsheet_id, 'insp_status_id' => 'cncld', 'insp_cancel_remarks' => 'Unit sold']], $edit['Rows']);
        $this->assertSame('Cancelled', Http::recorded()->last()[0]['Rows'][0]['inspl_last_action']);
        $this->assertFalse(Http::recorded()->contains(fn (array $pair): bool => $pair[0]['Action'] === 'Delete'));

        $inspection->refresh();
        $this->assertSame(MaintenanceInspection::PUSH_SENT, $inspection->push_state);
        $this->assertNotNull($inspection->appsheet_cancelled_at);
    }

    public function test_a_cancel_saved_while_the_inspection_is_being_sent_goes_out_in_the_same_run(): void
    {
        $inspection = $this->createInspection();
        $cancelled = false;

        Http::fake([self::API => function (Request $request) use ($inspection, &$cancelled) {
            if ($request['Action'] === 'Add' && str_contains($request->url(), '/insps/') && ! $cancelled) {
                $cancelled = true;
                app(InspectionManager::class)->cancel($inspection, 'Changed my mind', $this->manager);
            }

            return Http::response($request['Action'] === 'Find' ? [] : ['Rows' => $request['Rows']]);
        }]);

        $this->runPush($inspection);

        $this->assertContains('Edit insps', $this->calls());
        $inspection->refresh();
        $this->assertSame(MaintenanceInspection::PUSH_SENT, $inspection->push_state);
        $this->assertNotNull($inspection->appsheet_cancelled_at);
    }

    public function test_a_failed_push_is_kept_as_failed_with_the_error_and_never_shows_the_key(): void
    {
        $inspection = $this->createInspection();
        Http::fake([self::API => fn (Request $request) => $request['Action'] === 'Find'
            ? Http::response([])
            : Http::response(['title' => 'Bad request', 'detail' => 'Column insp_dep_id is invalid'], 400)]);

        $this->runPush($inspection);

        $inspection->refresh();
        $this->assertSame(MaintenanceInspection::PUSH_FAILED, $inspection->push_state);
        $this->assertStringContainsString('HTTP 400', $inspection->push_error);
        $this->assertStringContainsString('Column insp_dep_id is invalid', $inspection->push_error);
        $this->assertStringNotContainsString('secret-key', $inspection->push_error);
        $this->assertNull($inspection->appsheet_created_at);
        $this->assertSame(1, $inspection->push_attempts);
        Mail::assertNothingQueued();
    }

    public function test_nothing_is_sent_while_sending_is_switched_off(): void
    {
        $inspection = $this->createInspection();
        config(['services.appsheet.enabled' => false]);
        Http::fake();

        $this->runPush($inspection);
        $this->artisan('inspections:push-pending')->expectsOutputToContain('switched off')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(MaintenanceInspection::PUSH_PENDING, $inspection->fresh()->push_state);
        $this->assertSame(0, $inspection->fresh()->push_attempts);
    }

    public function test_push_pending_retries_failed_sends_with_a_growing_wait(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00'));
        $inspection = $this->createInspection(fakeQueueAfter: false);
        $inspection->forceFill(['push_state' => MaintenanceInspection::PUSH_FAILED, 'push_attempts' => 3, 'push_attempted_at' => now()->subMinutes(2)])->save();
        $this->fakeEmptyAppSheet();

        // after 3 attempts it waits 4 minutes
        $this->artisan('inspections:push-pending')->expectsOutputToContain('Nothing to send')->assertSuccessful();
        Http::assertNothingSent();

        $this->travel(3)->minutes();
        $this->artisan('inspections:push-pending')->expectsOutputToContain("{$inspection->inspection_no}: sent")->assertSuccessful();

        $this->assertSame(MaintenanceInspection::PUSH_SENT, $inspection->fresh()->push_state);
        $this->assertSame(4, $inspection->fresh()->push_attempts);
    }

    public function test_push_pending_all_ignores_the_wait(): void
    {
        $inspection = $this->createInspection(fakeQueueAfter: false);
        $inspection->forceFill(['push_state' => MaintenanceInspection::PUSH_FAILED, 'push_attempts' => 9, 'push_attempted_at' => now()])->save();
        $this->fakeEmptyAppSheet();

        $this->artisan('inspections:push-pending', ['--all' => true])->assertSuccessful();

        $this->assertSame(MaintenanceInspection::PUSH_SENT, $inspection->fresh()->push_state);
    }

    public function test_a_sent_inspection_is_not_sent_again(): void
    {
        $inspection = $this->createInspection();
        $inspection->forceFill(['push_state' => MaintenanceInspection::PUSH_SENT])->save();
        Http::fake();

        $this->runPush($inspection);

        Http::assertNothingSent();
    }

    public function test_the_resend_action_is_offered_only_after_a_failed_send(): void
    {
        $inspection = $this->createInspection();
        $this->actingAs($this->manager);

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertActionHidden('resend');

        $inspection->forceFill(['push_state' => MaintenanceInspection::PUSH_FAILED, 'push_error' => 'timeout'])->save();

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertActionVisible('resend')
            ->callAction('resend');

        $this->assertSame(MaintenanceInspection::PUSH_PENDING, $inspection->fresh()->push_state);
        $this->assertNull($inspection->fresh()->push_error);
        Queue::assertPushed(PushInspectionToAppSheet::class, 1);
    }

    public function test_the_client_needs_configuration_and_quotes_values(): void
    {
        config(['services.appsheet.access_key' => '']);

        $this->assertFalse(app(AppSheetClient::class)->isEnabled());
        $this->assertSame('"say ""hi"""', AppSheetClient::quote('say "hi"'));

        $this->expectException(AppSheetException::class);
        $this->expectExceptionMessage('not configured');

        app(AppSheetClient::class)->find('insps');
    }

    public function test_the_client_reads_both_answer_shapes_and_retries_only_safe_calls(): void
    {
        Sleep::fake();

        Http::fakeSequence(self::API)
            ->push([['insp_id' => 'a']])
            ->push(['Rows' => [['insp_id' => 'b']]])
            ->push('', 200)
            ->push('busy', 503)
            ->push([['insp_id' => 'c']])
            ->push('busy', 503);

        $client = app(AppSheetClient::class);

        $this->assertSame([['insp_id' => 'a']], $client->find('insps'));
        $this->assertSame([['insp_id' => 'b']], $client->add('insps', [['insp_id' => 'b']]));
        $this->assertSame([], $client->edit('insps', [['insp_id' => 'b']]));
        $this->assertSame([['insp_id' => 'c']], $client->find('insps', '[insp_id] = "c"'), 'a Find is retried after a 503');

        try {
            $client->add('insps', [['insp_id' => 'd']]);
            $this->fail('an Add that got a 503 should fail, not be retried');
        } catch (AppSheetException $exception) {
            $this->assertStringContainsString('HTTP 503', $exception->getMessage());
        }

        Http::assertSentCount(6);
        $this->assertSame('Filter(insps, [insp_id] = "c")', Http::recorded()[4][0]['Properties']['Selector']);
    }

    public function test_the_pusher_refuses_an_inspection_without_an_appsheet_id(): void
    {
        $inspection = MaintenanceInspection::factory()->create(['appsheet_id' => null]);

        $this->expectException(AppSheetException::class);

        app(AppSheetInspectionPusher::class)->push($inspection);
    }
}
