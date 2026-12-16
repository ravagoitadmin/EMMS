<?php

namespace Tests\Feature;

use App\Filament\Resources\AdminManagers\Pages\CreateAdminManager;
use App\Filament\Resources\AdminManagers\Pages\EditAdminManager;
use App\Filament\Resources\InspectionChecklists\InspectionChecklistResource;
use App\Filament\Resources\Technicians\Pages\CreateTechnician;
use App\Filament\Resources\Technicians\Pages\EditTechnician;
use App\Filament\Resources\Technicians\Pages\ListTechnicians;
use App\Jobs\PushMemberToAppSheet;
use App\Models\AppUser;
use App\Models\Technician;
use App\Services\AppSheet\MemberRoles;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The Members screen: a maintenance manager keeps the technicians and verifiers of their own department, and every
 * change is sent to AppSheet.
 */
class DepartmentMembersTest extends TestCase
{
    private int $mechId;

    private int $elecId;

    private int $opsId;

    private AppUser $manager;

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
            $table->string('user_mname')->nullable();
            $table->string('user_lname')->nullable();
            $table->string('user_email')->nullable();
            $table->string('user_contact_no')->nullable();
            $table->text('user_fb_profile_link')->nullable();
            $table->unsignedBigInteger('user_dep_id')->nullable();
            $table->boolean('is_active')->default(true);
        });

        $this->mechId = DB::table('departments')->insertGetId(['dep_code' => 'MECH', 'dep_name' => 'Mechanical', 'is_maintenance' => true]);
        $this->elecId = DB::table('departments')->insertGetId(['dep_code' => 'ELEC', 'dep_name' => 'Electrical', 'is_maintenance' => true]);
        $this->opsId = DB::table('departments')->insertGetId(['dep_code' => 'OPS', 'dep_name' => 'Operations', 'is_maintenance' => false]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['super_admin', 'manager', 'technician', 'requestor'] as $role) {
            Role::create(['name' => $role, 'guard_name' => 'web']);
        }
        (require base_path('database/migrations/2026_12_03_085656_add_verifier_role.php'))->up();
        DB::table('roles')->whereNull('display_name')->update(['display_name' => DB::raw('name')]);

        foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete'] as $ability) {
            Permission::create(['name' => "{$ability}:TechnicianResource", 'guard_name' => 'web']);
        }
        Role::findByName('manager')->givePermissionTo(Permission::all());
        Role::findByName('super_admin')->givePermissionTo(Permission::all());
        Role::findByName('technician')->givePermissionTo(['ViewAny:TechnicianResource', 'View:TechnicianResource']);

        $this->manager = $this->makeUser($this->mechId, ['manager'], 'manager@example.com');

        Filament::setCurrentPanel('admin');
        Queue::fake();
    }

    /**
     * @param  list<string>  $roles
     */
    private function makeUser(?int $departmentId, array $roles, ?string $email = null): Technician
    {
        $user = Technician::create([
            'user_fname' => 'Juan',
            'user_lname' => 'Cruz',
            'user_email' => $email ?? fake()->unique()->safeEmail(),
            'user_dep_id' => $departmentId,
            'is_active' => true,
        ]);

        $user->assignRole($roles);

        return $user->fresh();
    }

    private function roleIds(string ...$names): array
    {
        return Role::query()->whereIn('name', $names)->pluck('id')->map(fn ($id): string => (string) $id)->all();
    }

    public function test_the_shared_arrival_report_address_can_be_added_as_an_electrical_user(): void
    {
        config(['arrival_reports.emails' => 'maintenance@ravago.com.ph']);
        $this->actingAs($this->makeUser($this->opsId, ['super_admin']));

        Livewire::test(CreateTechnician::class)
            ->fillForm([
                'user_fname' => 'Shared',
                'user_lname' => 'Mailbox',
                'user_email' => 'maintenance@ravago.com.ph',
                'user_dep_id' => $this->elecId,
                'roles' => $this->roleIds('technician'),
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $member = Technician::query()->where('user_email', 'maintenance@ravago.com.ph')->sole();
        $this->assertSame($this->elecId, (int) $member->user_dep_id);
    }

    public function test_an_account_that_already_has_such_an_address_can_still_be_edited(): void
    {
        $member = $this->makeUser($this->mechId, ['technician'], 'maintenance@ravago.com.ph');
        config(['arrival_reports.emails' => 'maintenance@ravago.com.ph']);
        $this->actingAs($this->manager);

        Livewire::test(EditTechnician::class, ['record' => $member->getKey()])
            ->fillForm(['user_fname' => 'Renamed', 'roles' => $this->roleIds('technician')])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_an_admin_manager_added_or_changed_is_sent_to_appsheet(): void
    {
        foreach (['ViewAny', 'View', 'Create', 'Update'] as $ability) {
            Role::findByName('super_admin')->givePermissionTo(Permission::create(['name' => "{$ability}:AdminManagerResource", 'guard_name' => 'web']));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->makeUser($this->opsId, ['super_admin']));

        Livewire::test(CreateAdminManager::class)
            ->fillForm(['user_fname' => 'Ada', 'user_lname' => 'Santos', 'user_email' => 'ada@example.com', 'user_dep_id' => $this->opsId, 'is_active' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        Queue::assertPushed(PushMemberToAppSheet::class, fn (PushMemberToAppSheet $job): bool => $job->emails === ['ada@example.com']);

        $admin = AppUser::query()->where('user_email', 'ada@example.com')->sole();
        // The screen lists asset managers only.
        Role::findOrCreate('asset_manager', 'web');
        $admin->assignRole('asset_manager');

        Livewire::test(EditAdminManager::class, ['record' => $admin->getKey()])
            ->fillForm(['user_email' => 'ada.santos@example.com'])
            ->call('save')
            ->assertHasNoFormErrors();

        Queue::assertPushed(PushMemberToAppSheet::class, fn (PushMemberToAppSheet $job): bool => $job->emails === ['ada.santos@example.com', 'ada@example.com']);
    }

    public function test_the_templates_screen_is_called_inspection_templates(): void
    {
        $this->assertSame('Inspection Templates', InspectionChecklistResource::getNavigationLabel());
        $this->assertSame('Inspection Template', InspectionChecklistResource::getModelLabel());
    }

    public function test_a_manager_sees_only_their_own_department(): void
    {
        $own = $this->makeUser($this->mechId, ['technician']);
        $other = $this->makeUser($this->elecId, ['technician']);
        $this->actingAs($this->manager);

        Livewire::test(ListTechnicians::class)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$other, $this->manager]);
    }

    public function test_a_manager_adds_a_member_to_their_own_department_and_it_is_sent_to_appsheet(): void
    {
        $this->actingAs($this->manager);

        Livewire::test(CreateTechnician::class)
            ->fillForm([
                'user_fname' => 'Pedro',
                'user_lname' => 'Reyes',
                'user_email' => 'pedro@example.com',
                // Ignored for a manager: members always join the manager's department.
                'user_dep_id' => $this->elecId,
                'roles' => $this->roleIds('technician', 'verifier'),
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $member = Technician::query()->where('user_email', 'pedro@example.com')->sole();
        $this->assertSame($this->mechId, (int) $member->user_dep_id);
        $this->assertEqualsCanonicalizing(['technician', 'verifier'], $member->roles->pluck('name')->all());
        Queue::assertPushed(PushMemberToAppSheet::class, fn (PushMemberToAppSheet $job): bool => $job->emails === ['pedro@example.com']);
    }

    public function test_a_member_needs_a_role_and_only_technician_or_verifier_can_be_given(): void
    {
        $this->actingAs($this->manager);

        Livewire::test(CreateTechnician::class)
            ->fillForm(['user_fname' => 'Pedro', 'user_lname' => 'Reyes', 'user_email' => 'pedro@example.com', 'roles' => []])
            ->call('create')
            ->assertHasFormErrors(['roles' => 'required']);

        Livewire::test(CreateTechnician::class)
            ->fillForm(['user_fname' => 'Pedro', 'user_lname' => 'Reyes', 'user_email' => 'pedro@example.com', 'roles' => $this->roleIds('manager')])
            ->call('create')
            ->assertHasFormErrors(['roles.0']);

        $this->assertFalse(Technician::query()->where('user_email', 'pedro@example.com')->exists());
        Queue::assertNotPushed(PushMemberToAppSheet::class);
    }

    public function test_a_super_admin_chooses_a_maintenance_department(): void
    {
        $admin = $this->makeUser($this->opsId, ['super_admin']);
        $this->actingAs($admin);

        Livewire::test(CreateTechnician::class)
            ->fillForm(['user_fname' => 'Pedro', 'user_lname' => 'Reyes', 'user_email' => 'pedro@example.com', 'user_dep_id' => $this->opsId, 'roles' => $this->roleIds('technician')])
            ->call('create')
            ->assertHasFormErrors(['user_dep_id']);

        Livewire::test(CreateTechnician::class)
            ->fillForm(['user_fname' => 'Pedro', 'user_lname' => 'Reyes', 'user_email' => 'pedro@example.com', 'user_dep_id' => $this->elecId, 'roles' => $this->roleIds('technician')])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($this->elecId, (int) Technician::query()->where('user_email', 'pedro@example.com')->value('user_dep_id'));
    }

    public function test_editing_a_member_sends_the_new_and_the_old_email_to_appsheet(): void
    {
        $member = $this->makeUser($this->mechId, ['technician'], 'old@example.com');
        $this->actingAs($this->manager);

        Livewire::test(EditTechnician::class, ['record' => $member->getKey()])
            ->fillForm(['user_email' => 'new@example.com', 'roles' => $this->roleIds('verifier')])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['verifier'], $member->fresh()->roles->pluck('name')->all());
        Queue::assertPushed(PushMemberToAppSheet::class, fn (PushMemberToAppSheet $job): bool => $job->emails === ['new@example.com', 'old@example.com']);
    }

    public function test_switching_roles_in_the_list_is_sent_to_appsheet(): void
    {
        $member = $this->makeUser($this->mechId, ['technician'], 'tech@example.com');
        $this->actingAs($this->manager);

        Livewire::test(ListTechnicians::class)
            ->call('updateTableColumnState', 'has_verifier_role', (string) $member->getKey(), true)
            ->assertNotified('Verifier role given');

        $this->assertTrue($member->fresh()->hasRole('verifier'));

        Livewire::test(ListTechnicians::class)
            ->call('updateTableColumnState', 'has_technician_role', (string) $member->getKey(), false)
            ->assertNotified('Technician role taken away');

        $this->assertSame(['verifier'], $member->fresh()->roles->pluck('name')->all());
        Queue::assertPushed(PushMemberToAppSheet::class, 2);
    }

    public function test_the_last_role_cannot_be_switched_off(): void
    {
        $member = $this->makeUser($this->mechId, ['technician']);
        $this->actingAs($this->manager);

        Livewire::test(ListTechnicians::class)
            ->call('updateTableColumnState', 'has_technician_role', (string) $member->getKey(), false)
            ->assertNotified('Technician role not changed');

        $this->assertTrue($member->fresh()->hasRole('technician'));
        Queue::assertNotPushed(PushMemberToAppSheet::class);
    }

    public function test_a_manager_cannot_change_members_of_another_department_or_other_managers(): void
    {
        $otherDepartment = $this->makeUser($this->elecId, ['technician']);
        $fellowManager = $this->makeUser($this->mechId, ['manager']);
        $roles = app(MemberRoles::class);

        $this->assertFalse($this->manager->can('update', $otherDepartment));
        $this->assertFalse($this->manager->can('update', $fellowManager));
        $this->assertFalse($this->manager->can('delete', $fellowManager));

        foreach ([$otherDepartment, $fellowManager] as $member) {
            try {
                $roles->set($member, 'verifier', true, $this->manager);
                $this->fail('The role should not have been given.');
            } catch (AuthorizationException) {
                $this->assertFalse($member->fresh()->hasRole('verifier'));
            }
        }

        // The page refuses a hand-made request for another department's member too.
        $this->actingAs($this->manager);
        Livewire::test(EditTechnician::class, ['record' => $fellowManager->getKey()])->assertForbidden();
        Queue::assertNotPushed(PushMemberToAppSheet::class);
    }

    public function test_only_technician_and_verifier_roles_can_be_switched(): void
    {
        $member = $this->makeUser($this->mechId, ['technician']);

        $this->expectException(ValidationException::class);

        app(MemberRoles::class)->set($member, 'manager', true, $this->manager);
    }

    public function test_managers_of_other_departments_and_technicians_cannot_keep_members(): void
    {
        $member = $this->makeUser($this->mechId, ['technician']);
        $technician = $this->makeUser($this->mechId, ['technician']);
        $requestorManager = $this->makeUser($this->opsId, ['manager']);

        $this->assertFalse($technician->can('create', Technician::class));
        $this->assertFalse($technician->can('update', $member));
        $this->assertFalse($requestorManager->can('create', Technician::class));
        $this->assertTrue($this->manager->can('create', Technician::class));
        $this->assertTrue($this->manager->can('update', $member));
    }

    public function test_deleting_a_member_takes_them_off_appsheet(): void
    {
        $member = $this->makeUser($this->mechId, ['technician'], 'gone@example.com');
        $this->actingAs($this->manager);

        Livewire::test(EditTechnician::class, ['record' => $member->getKey()])
            ->callAction(DeleteAction::class);

        $this->assertNull(Technician::query()->find($member->getKey()));
        Queue::assertPushed(PushMemberToAppSheet::class, fn (PushMemberToAppSheet $job): bool => $job->emails === ['gone@example.com']);
    }
}
