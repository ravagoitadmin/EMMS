<?php

namespace Tests\Feature;

use App\Filament\Resources\InspectionChecklists\Pages\CreateInspectionChecklist;
use App\Filament\Resources\InspectionChecklists\Pages\EditInspectionChecklist;
use App\Filament\Resources\InspectionChecklists\Pages\ListInspectionChecklists;
use App\Jobs\PushChecklistToAppSheet;
use App\Jobs\PushMemberToAppSheet;
use App\Models\AppUser;
use App\Models\InspectionChecklist;
use App\Models\InspectionChecklistItem;
use App\Models\MaintenanceInspection;
use App\Services\AppSheet\AppSheetChecklistPusher;
use App\Services\AppSheet\AppSheetClient;
use App\Services\AppSheet\AppSheetMemberPusher;
use App\Services\Google\GoogleSheetReader;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Fakes\FakeGoogleSheetReader;
use Tests\TestCase;

class AppSheetChecklistsAndMembersTest extends TestCase
{
    private const API = 'https://api.appsheet.com/api/v2/apps/test-app/tables/*';

    private int $mechId;

    private int $elecId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'activitylog.enabled' => false,
            'services.appsheet.enabled' => true,
            'services.appsheet.app_id' => 'test-app',
            'services.appsheet.access_key' => 'secret-key',
            'services.appsheet.base_url' => 'https://api.appsheet.com/api/v2',
        ]);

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
        (require base_path('database/migrations/2026_12_03_085656_add_verifier_role.php'))->up();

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

    /**
     * @param  array<string, list<array<string, string>>>  $tables  rows AppSheet already has, per table
     */
    private function fakeAppSheet(array $tables = []): void
    {
        // Unless a test says otherwise, AppSheet already lists every EMS role and department.
        $tables += [
            'roles' => Role::query()->get()->map(fn (Role $role): array => ['role_id' => $role->name, 'role_name' => $role->display_name ?: str($role->name)->headline()->toString()])->all(),
            'departments' => DB::table('departments')->get()->map(fn (object $department): array => ['dep_code' => $department->dep_code])->all(),
        ];

        Http::fake([self::API => fn (Request $request) => Http::response(
            $request['Action'] === 'Find' ? ($tables[basename(dirname($request->url()))] ?? []) : ['Rows' => $request['Rows']],
        )]);
    }

    /**
     * @return list<array{0: string, 1: list<array<string, mixed>>}> [action and table, rows] of every change sent
     */
    private function changes(): array
    {
        return Http::recorded()
            ->reject(fn (array $pair): bool => $pair[0]['Action'] === 'Find')
            ->map(fn (array $pair): array => [$pair[0]['Action'].' '.basename(dirname($pair[0]->url())), $pair[0]['Rows']])
            ->values()->all();
    }

    private function checklist(string $department = 'MECH'): InspectionChecklist
    {
        $checklist = InspectionChecklist::factory()->create(['appsheet_id' => 'chk00001', 'name' => 'FORKLIFT POI', 'department_code' => $department]);
        InspectionChecklistItem::factory()->create(['inspection_checklist_id' => $checklist->id, 'appsheet_id' => 'item0001', 'name' => 'Brakes', 'sort_order' => 1]);
        InspectionChecklistItem::factory()->create(['inspection_checklist_id' => $checklist->id, 'appsheet_id' => 'item0002', 'name' => 'Horn', 'sort_order' => 2]);

        return $checklist;
    }

    public function test_a_manager_creates_a_template_for_their_own_department_and_it_is_queued_for_appsheet(): void
    {
        Queue::fake();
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
        $this->assertSame(InspectionChecklist::PUSH_PENDING, $checklist->push_state);
        Queue::assertPushed(PushChecklistToAppSheet::class, fn (PushChecklistToAppSheet $job): bool => $job->checklistId === $checklist->id);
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

    public function test_deleting_an_unused_template_removes_it_from_appsheet(): void
    {
        $checklist = $this->checklist();
        $this->actingAs($this->makeUser($this->mechId, ['manager']));
        $this->fakeAppSheet([
            'checklist_items' => [['chki_id' => 'item0001'], ['chki_id' => 'item0002']],
            'checklists' => [['chk_id' => 'chk00001']],
        ]);

        Livewire::test(EditInspectionChecklist::class, ['record' => $checklist->id])
            ->callAction(DeleteAction::class);

        $this->assertSame(0, InspectionChecklist::query()->count());
        $this->assertSame(0, InspectionChecklistItem::query()->count());
        $this->assertSame([
            ['Delete checklist_items', [['chki_id' => 'item0001'], ['chki_id' => 'item0002']]],
            ['Delete checklists', [['chk_id' => 'chk00001']]],
        ], $this->changes());
    }

    public function test_a_new_template_is_added_to_appsheet_with_its_items(): void
    {
        $checklist = $this->checklist();
        $this->fakeAppSheet();

        PushChecklistToAppSheet::dispatchSync($checklist->id);

        $this->assertSame([
            ['Add checklists', [['chk_id' => 'chk00001', 'chk_name' => 'FORKLIFT POI', 'chk_type' => 'poi', 'chk_dep_code' => 'MECH']]],
            ['Add checklist_items', [
                ['chki_id' => 'item0001', 'chki_name' => 'Brakes', 'chki_chk_id' => 'chk00001'],
                ['chki_id' => 'item0002', 'chki_name' => 'Horn', 'chki_chk_id' => 'chk00001'],
            ]],
        ], $this->changes());

        $this->assertSame(InspectionChecklist::PUSH_SENT, $checklist->fresh()->push_state);
        $this->assertNotNull($checklist->fresh()->pushed_at);
    }

    public function test_a_changed_template_adds_renames_and_removes_items_in_appsheet(): void
    {
        $checklist = $this->checklist();
        $checklist->items()->where('appsheet_id', 'item0002')->update(['name' => 'Horn and lights']);
        InspectionChecklistItem::factory()->create(['inspection_checklist_id' => $checklist->id, 'appsheet_id' => 'item0003', 'name' => 'Tyres', 'sort_order' => 3]);

        $this->fakeAppSheet([
            'checklists' => [['chk_id' => 'chk00001', 'chk_name' => 'OLD NAME']],
            'checklist_items' => [
                ['chki_id' => 'item0001', 'chki_name' => 'Brakes'],
                ['chki_id' => 'item0002', 'chki_name' => 'Horn'],
                ['chki_id' => 'item9999', 'chki_name' => 'Removed in EMS'],
            ],
        ]);

        app(AppSheetChecklistPusher::class)->push($checklist);

        $this->assertSame([
            ['Edit checklists', [['chk_id' => 'chk00001', 'chk_name' => 'FORKLIFT POI', 'chk_type' => 'poi', 'chk_dep_code' => 'MECH']]],
            ['Add checklist_items', [['chki_id' => 'item0003', 'chki_name' => 'Tyres', 'chki_chk_id' => 'chk00001']]],
            ['Edit checklist_items', [['chki_id' => 'item0002', 'chki_name' => 'Horn and lights', 'chki_chk_id' => 'chk00001']]],
            ['Delete checklist_items', [['chki_id' => 'item9999']]],
        ], $this->changes());
    }

    public function test_a_failed_template_send_is_marked_failed(): void
    {
        $checklist = $this->checklist();
        Http::fake([self::API => Http::response(['detail' => 'Table not found'], 404)]);

        PushChecklistToAppSheet::dispatchSync($checklist->id);

        $checklist->refresh();
        $this->assertSame(InspectionChecklist::PUSH_FAILED, $checklist->push_state);
        $this->assertStringContainsString('Table not found', $checklist->push_error);
    }

    public function test_push_pending_retries_a_failed_template_at_most_every_ten_minutes(): void
    {
        $checklist = $this->checklist();
        $checklist->forceFill(['push_state' => InspectionChecklist::PUSH_FAILED, 'updated_at' => now()->subHour(), 'pushed_at' => now()->subMinutes(5)])->saveQuietly();
        $this->fakeAppSheet();

        $this->artisan('inspections:push-pending')->expectsOutputToContain('Nothing to send')->assertSuccessful();

        $this->travel(6)->minutes();
        $this->artisan('inspections:push-pending')->expectsOutputToContain('Checklist FORKLIFT POI: sent')->assertSuccessful();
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
        $this->assertSame(InspectionChecklist::PUSH_SENT, $forklift->push_state);
        $this->assertSame(['i2', 'i1'], $forklift->items()->orderBy('sort_order')->pluck('appsheet_id')->all());
        $this->assertSame('poi', InspectionChecklist::query()->where('appsheet_id', 'c2')->value('type'), 'an unknown type falls back to poi');
        $this->assertSame(2, InspectionChecklist::query()->count());
        $this->assertSame(3, InspectionChecklistItem::query()->count());
    }

    public function test_members_are_added_updated_and_taken_away_roles_removed(): void
    {
        $this->makeUser($this->mechId, ['technician'], 'Tech.One@example.com', firstName: 'Tech', lastName: 'One');
        $this->makeUser($this->elecId, ['technician', 'verifier'], 'both@example.com', firstName: 'Both', lastName: 'Roles');
        $this->makeUser($this->mechId, ['technician'], 'inactive@example.com', active: false);
        $this->makeUser($this->mechId, ['manager'], 'boss@example.com');

        $this->fakeAppSheet([
            'user_role' => [
                ['ur_id' => 'r1', 'ur_user_id' => 'tech.one@example.com', 'ur_role_id' => 'technician'],
                ['ur_id' => 'r2', 'ur_user_id' => 'inactive@example.com', 'ur_role_id' => 'technician'],
                ['ur_id' => 'r3', 'ur_user_id' => 'left@example.com', 'ur_role_id' => 'verifier'],
                ['ur_id' => 'r4', 'ur_user_id' => 'boss@example.com', 'ur_role_id' => 'manager'],
            ],
            'users' => [
                ['user_email' => 'Tech.One@example.com', 'user_fullname' => 'Old Name', 'user_dep_code' => 'MECH'],
            ],
        ]);

        $result = app(AppSheetMemberPusher::class)->syncAll();

        $changes = collect($this->changes())->mapWithKeys(fn (array $change): array => [$change[0] => $change[1]]);

        $this->assertSame([
            ['user_email' => 'both@example.com', 'user_fullname' => 'Both Roles', 'user_dep_code' => 'ELEC'],
            ['user_email' => 'boss@example.com', 'user_fullname' => 'Juan Cruz', 'user_dep_code' => 'MECH'],
        ], $changes['Add users']);
        $this->assertSame([['user_email' => 'Tech.One@example.com', 'user_fullname' => 'Tech One', 'user_dep_code' => 'MECH']], $changes['Edit users']);
        $this->assertEqualsCanonicalizing(
            ['both@example.com technician', 'both@example.com verifier'],
            collect($changes['Add user_role'])->map(fn (array $row): string => "{$row['ur_user_id']} {$row['ur_role_id']}")->all(),
        );
        $this->assertSame([['ur_id' => 'r2'], ['ur_id' => 'r3']], $changes['Delete user_role'], 'the manager still holds that role');
        $this->assertSame(['added' => 2, 'removed' => 2, 'users' => 3, 'roles' => 0, 'departments' => 0], $result);
    }

    public function test_a_role_nobody_holds_in_ems_yet_is_left_alone_in_appsheet(): void
    {
        $this->makeUser($this->mechId, ['technician'], 'tech@example.com');
        $this->fakeAppSheet([
            'user_role' => [
                ['ur_id' => 'r1', 'ur_user_id' => 'tech@example.com', 'ur_role_id' => 'technician'],
                ['ur_id' => 'r2', 'ur_user_id' => 'verifier.in.appsheet@example.com', 'ur_role_id' => 'verifier'],
            ],
            'users' => [['user_email' => 'tech@example.com', 'user_fullname' => 'Juan Cruz', 'user_dep_code' => 'MECH']],
        ]);

        $result = app(AppSheetMemberPusher::class)->syncAll();

        $this->assertSame([], $this->changes());
        $this->assertSame(['added' => 0, 'removed' => 0, 'users' => 0, 'roles' => 0, 'departments' => 0], $result);
    }

    public function test_every_active_user_is_sent_with_all_their_roles(): void
    {
        Role::create(['name' => 'requestor', 'guard_name' => 'web']);
        $this->makeUser($this->mechId, ['super_admin', 'manager'], 'admin@example.com');
        $this->makeUser($this->elecId, ['requestor'], 'requestor@example.com');
        $this->fakeAppSheet();

        app(AppSheetMemberPusher::class)->syncAll();

        $changes = collect($this->changes())->mapWithKeys(fn (array $change): array => [$change[0] => $change[1]]);
        $this->assertSame(['admin@example.com', 'requestor@example.com'], array_column($changes['Add users'], 'user_email'));
        $this->assertEqualsCanonicalizing(
            ['admin@example.com manager', 'admin@example.com super_admin', 'requestor@example.com requestor'],
            collect($changes['Add user_role'])->map(fn (array $row): string => "{$row['ur_user_id']} {$row['ur_role_id']}")->all(),
        );
    }

    public function test_missing_role_names_and_departments_are_added_and_none_are_deleted(): void
    {
        Role::query()->where('name', 'manager')->update(['display_name' => 'Manager']);
        Role::query()->where('name', 'technician')->update(['display_name' => 'Technician']);
        $this->makeUser($this->elecId, ['technician'], 'tech@example.com');
        $this->fakeAppSheet([
            'roles' => [['role_id' => 'technician', 'role_name' => 'Old Name'], ['role_id' => 'appsheet_only', 'role_name' => 'AppSheet Only']],
            'departments' => [['dep_code' => 'MECH']],
            'users' => [['user_email' => 'tech@example.com', 'user_fullname' => 'Juan Cruz', 'user_dep_code' => 'ELEC']],
            'user_role' => [
                ['ur_id' => 'r1', 'ur_user_id' => 'tech@example.com', 'ur_role_id' => 'technician'],
                ['ur_id' => 'r2', 'ur_user_id' => 'tech@example.com', 'ur_role_id' => 'appsheet_only'],
            ],
        ]);

        $result = app(AppSheetMemberPusher::class)->syncAll();

        $changes = collect($this->changes())->mapWithKeys(fn (array $change): array => [$change[0] => $change[1]]);
        $this->assertEqualsCanonicalizing(['super_admin', 'manager', 'verifier'], array_column($changes['Add roles'], 'role_id'));
        $this->assertSame([['role_id' => 'technician', 'role_name' => 'Technician']], $changes['Edit roles']);
        $this->assertSame([['dep_code' => 'ELEC', 'dep_name' => 'Electrical', 'is_maintenance' => 'TRUE']], $changes['Add departments']);
        $this->assertSame([], $changes->keys()->filter(fn (string $change): bool => str_starts_with($change, 'Delete'))->values()->all());
        $this->assertSame(4, $result['roles']);
        $this->assertSame(1, $result['departments']);
    }

    public function test_a_role_taken_from_its_only_holder_is_removed_too(): void
    {
        $this->makeUser($this->mechId, ['technician'], 'was.manager@example.com');
        $this->fakeAppSheet([
            'users' => [['user_email' => 'was.manager@example.com', 'user_fullname' => 'Juan Cruz', 'user_dep_code' => 'MECH']],
            'user_role' => [
                ['ur_id' => 'r1', 'ur_user_id' => 'was.manager@example.com', 'ur_role_id' => 'technician'],
                ['ur_id' => 'r2', 'ur_user_id' => 'was.manager@example.com', 'ur_role_id' => 'manager'],
            ],
        ]);

        app(AppSheetMemberPusher::class)->syncAll();

        $this->assertSame([['Delete user_role', [['ur_id' => 'r2']]]], $this->changes());
    }

    public function test_an_empty_ems_never_takes_roles_away_in_appsheet(): void
    {
        $this->fakeAppSheet([
            'user_role' => [['ur_id' => 'r1', 'ur_user_id' => 'someone@example.com', 'ur_role_id' => 'manager']],
        ]);

        app(AppSheetMemberPusher::class)->syncAll();

        $this->assertSame([], $this->changes());
    }

    public function test_two_member_syncs_never_run_at_the_same_time(): void
    {
        $this->makeUser($this->mechId, ['technician'], 'tech@example.com');
        $freeDuringCalls = [];
        Http::fake([self::API => function (Request $request) use (&$freeDuringCalls) {
            $lock = Cache::lock('appsheet:members', 5);
            $freeDuringCalls[] = $free = $lock->get();

            if ($free) {
                $lock->release();
            }

            return Http::response($request['Action'] === 'Find' ? [] : ['Rows' => $request['Rows']]);
        }]);

        app(AppSheetMemberPusher::class)->syncAll();
        app(AppSheetMemberPusher::class)->syncEmail('tech@example.com');

        $this->assertNotEmpty($freeDuringCalls);
        $this->assertNotContains(true, $freeDuringCalls);
        $this->assertTrue(Cache::lock('appsheet:members', 5)->get(), 'the lock is given back afterwards');
    }

    public function test_the_member_job_syncs_the_new_and_the_old_email_after_an_email_change(): void
    {
        $this->makeUser($this->mechId, ['technician'], 'new@example.com');
        $this->fakeAppSheet([
            'user_role' => [['ur_id' => 'r1', 'ur_user_id' => 'old@example.com', 'ur_role_id' => 'technician']],
        ]);

        PushMemberToAppSheet::dispatchSync(['New@example.com', 'old@example.com']);

        $selectors = Http::recorded()
            // The role names and departments are read whole; only the person's rows are picked out by email.
            ->filter(fn (array $pair): bool => $pair[0]['Action'] === 'Find' && isset($pair[0]['Properties']['Selector']))
            ->map(fn (array $pair): string => $pair[0]['Properties']['Selector'])
            ->values()->all();

        $this->assertContains('Filter(user_role, LOWER([ur_user_id]) = "new@example.com")', $selectors);
        $this->assertContains('Filter(user_role, LOWER([ur_user_id]) = "old@example.com")', $selectors);
        $this->assertContains(['Delete user_role', [['ur_id' => 'r1']]], $this->changes());
    }

    public function test_the_checklist_migration_can_run_again_after_stopping_halfway(): void
    {
        Schema::table('inspection_checklist_items', fn (Blueprint $table) => $table->dropIndex('checklist_items_order_index'));

        (require base_path('database/migrations/2026_12_03_085650_create_inspection_checklists_tables.php'))->up();

        $this->assertTrue(Schema::hasIndex('inspection_checklist_items', 'checklist_items_order_index'));
        $this->assertTrue(Schema::hasTable('inspection_checklists'));
    }

    public function test_push_members_does_nothing_while_sending_is_switched_off(): void
    {
        config(['services.appsheet.enabled' => false]);
        Http::fake();

        $this->artisan('appsheet:push-members')->expectsOutputToContain('switched off')->assertSuccessful();
        PushMemberToAppSheet::dispatchSync(['someone@example.com']);

        Http::assertNothingSent();
        $this->assertFalse(app(AppSheetClient::class)->isEnabled());
    }
}
