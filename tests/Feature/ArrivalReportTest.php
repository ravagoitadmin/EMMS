<?php

namespace Tests\Feature;

use App\Filament\Resources\ArrivalReports\ArrivalReportResource;
use App\Filament\Resources\ArrivalReports\Pages\ListArrivalReports;
use App\Filament\Resources\ArrivalReports\Pages\ViewArrivalReport;
use App\Filament\Resources\ArrivalReports\RelationManagers\LogsRelationManager;
use App\Filament\Resources\ArrivalReports\Schemas\ArrivalReportInfolist;
use App\Filament\Resources\AssetMovements\Pages\ListAssetMovements;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Filament\Resources\Equipment\Pages\ViewEquipment;
use App\Filament\Resources\Equipment\RelationManagers\ArrivalReportsRelationManager as UnitArrivalReportsRelationManager;
use App\Filament\Resources\Equipment\Resources\WorkOrders\WorkOrderResource as UnitWorkOrderResource;
use App\Filament\Resources\WorkOrders\Pages\CreateWorkOrder;
use App\Filament\Resources\WorkOrders\Pages\ViewWorkOrder;
use App\Filament\Resources\WorkOrders\RelationManagers\ArrivalReportsRelationManager;
use App\Filament\Resources\WorkOrders\RelationManagers\InspectionsRelationManager;
use App\Filament\Resources\WorkOrders\WorkOrderResource;
use App\Mail\ArrivalReportMail;
use App\Models\AppUser;
use App\Models\ArrivalReport;
use App\Models\ArrivalReportLog;
use App\Models\ArrivalReportResponse;
use App\Models\AssetMovement;
use App\Models\Department;
use App\Models\Equipment;
use App\Models\Lessee;
use App\Models\LifecycleLog;
use App\Models\MaintenanceInspection;
use App\Models\WorkOrder;
use App\Services\ArrivalReports\ArrivalReportService;
use Carbon\Carbon;
use DomainException;
use Filament\Facades\Filament;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema as FilamentSchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Equipment Arrival Report: made by the asset team, answered by each maintenance department, reopened when its
 * work order is cancelled or rejected.
 */
class ArrivalReportTest extends AssetMovementTestCase
{
    private ArrivalReportService $service;

    private AppUser $assetAdmin;

    private AppUser $mechanicalManager;

    private AppUser $electricalManager;

    private int $mechanical;

    private int $electrical;

    private int $preventive;

    protected function setUp(): void
    {
        parent::setUp();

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

        Schema::create('lifecycle_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->string('action_id');
            $table->string('status_id');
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

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        $this->mechanical = Department::query()->insertGetId(['dep_code' => 'MECH', 'dep_name' => 'Mechanical', 'is_maintenance' => true]);
        $this->electrical = Department::query()->insertGetId(['dep_code' => 'ELEC', 'dep_name' => 'Electrical', 'is_maintenance' => true]);
        $this->preventive = Department::query()->insertGetId(['dep_code' => 'PREV', 'dep_name' => 'Preventive', 'is_maintenance' => true]);
        $operations = Department::query()->insertGetId(['dep_code' => 'OPS', 'dep_name' => 'Operations', 'is_maintenance' => false]);

        foreach (['manager', 'asset_admin'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        foreach (['ViewAny', 'View', 'Create', 'Update', 'Respond'] as $ability) {
            Permission::findOrCreate("{$ability}:ArrivalReportResource", 'web');
        }

        Permission::findOrCreate('ViewAny:AssetMovementResource', 'web');
        Permission::findOrCreate('View:AssetMovementResource', 'web');
        Role::findByName('manager')->givePermissionTo(['ViewAny:AssetMovementResource', 'View:AssetMovementResource']);
        Role::findByName('asset_admin')->givePermissionTo(['ViewAny:AssetMovementResource', 'View:AssetMovementResource']);
        Role::findByName('manager')->givePermissionTo(['ViewAny:ArrivalReportResource', 'View:ArrivalReportResource', 'Respond:ArrivalReportResource']);
        // A manager sees the inspections of their own department.
        foreach (['ViewAny', 'View', 'ViewDepartment'] as $ability) {
            Role::findByName('manager')->givePermissionTo(Permission::findOrCreate("{$ability}:MaintenanceInspectionResource", 'web'));
        }
        Role::findByName('asset_admin')->givePermissionTo(['ViewAny:ArrivalReportResource', 'View:ArrivalReportResource', 'Create:ArrivalReportResource', 'Update:ArrivalReportResource']);

        $this->assetAdmin = $this->person('Ana', 'Admin', $operations, 'asset_admin');
        $this->mechanicalManager = $this->person('Mia', 'Mech', $this->mechanical, 'manager');
        $this->electricalManager = $this->person('Eli', 'Elec', $this->electrical, 'manager');
        $this->person('Pat', 'Prev', $this->preventive, 'manager');
        $this->person('Ola', 'Ops', $operations, 'manager');
        $this->person('Ina', 'Inactive', $this->mechanical, 'manager', active: false);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->service = app(ArrivalReportService::class);
    }

    private function person(string $first, string $last, int $departmentId, string $role, bool $active = true): AppUser
    {
        $user = AppUser::create([
            'user_fname' => $first,
            'user_lname' => $last,
            'user_email' => strtolower("{$first}.{$last}").'@example.test',
            'user_dep_id' => $departmentId,
            'is_active' => $active,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function unit(): Equipment
    {
        return Equipment::factory()->equipment()->create(['lifecycle_status_id' => 'idle']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function trip(Equipment $unit, array $overrides = []): AssetMovement
    {
        return AssetMovement::query()->create($overrides + [
            'asset_id' => $unit->eqm_id,
            'time_out' => now()->subDays(3),
            'time_in' => now()->subHour(),
            'yard_in_id' => $this->yard->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function report(Equipment $unit, array $overrides = []): ArrivalReport
    {
        return $this->service->create($overrides + [
            'asset_id' => $unit->eqm_id,
            'department_ids' => [$this->mechanical, $this->electrical, $this->preventive],
            'report_date' => now()->toDateString(),
            'operator_name' => 'Juan Dela Cruz',
            'arrived_at' => now()->toDateString(),
            'yard_id' => $this->yard->id,
            'problem_during_operation' => 'Hydraulic leak',
            'reported_by_name' => 'Juan Dela Cruz',
        ], $this->assetAdmin);
    }

    private function workOrder(Equipment $unit, int $departmentId, string $status = 'inprog', ?string $number = null): WorkOrder
    {
        return WorkOrder::query()->create([
            'wo_no' => $number ?? 'WO'.fake()->unique()->numerify('#####'),
            'wo_eqm_id' => $unit->eqm_id,
            'wo_dep_id' => $departmentId,
            'wo_status_id' => $status,
            'wo_created_dt' => now(),
        ]);
    }

    private function answer(ArrivalReport $report, int $departmentId): ArrivalReportResponse
    {
        return $report->responses()->where('department_id', $departmentId)->sole();
    }

    public function test_a_work_order_has_tabs_for_its_units_arrival_reports_and_inspections(): void
    {
        Mail::fake();
        $this->createInspectionTable();
        Role::findByName('manager')->givePermissionTo(Permission::findOrCreate('ViewInspections:EquipmentResource', 'web'));
        $unit = Equipment::factory()->equipment()->create(['lifecycle_status_id' => 'idle', 'eqm_prc_code' => 'PRC-1']);
        $report = $this->report($unit);
        $otherReport = $this->report($this->unit());
        $workOrder = $this->workOrder($unit, $this->mechanical);
        $own = $this->inspection('PRC-1', 'MECH');
        $otherDepartment = $this->inspection('PRC-1', 'ELEC');
        $otherUnit = $this->inspection('PRC-2', 'MECH');
        $this->actingAs($this->mechanicalManager);

        foreach ([WorkOrderResource::getRelations(), UnitWorkOrderResource::getRelations()] as $tabs) {
            $this->assertContains(ArrivalReportsRelationManager::class, $tabs);
            $this->assertContains(InspectionsRelationManager::class, $tabs);
        }

        $this->assertTrue(ArrivalReportsRelationManager::canViewForRecord($workOrder, ViewWorkOrder::class));
        $this->assertTrue(InspectionsRelationManager::canViewForRecord($workOrder, ViewWorkOrder::class));
        $this->assertSame('1', ArrivalReportsRelationManager::getBadge($workOrder, ViewWorkOrder::class));
        $this->assertSame('1', InspectionsRelationManager::getBadge($workOrder, ViewWorkOrder::class));

        Livewire::test(ArrivalReportsRelationManager::class, ['ownerRecord' => $workOrder, 'pageClass' => ViewWorkOrder::class])
            ->assertCanSeeTableRecords([$report])
            ->assertCanNotSeeTableRecords([$otherReport]);

        Livewire::test(InspectionsRelationManager::class, ['ownerRecord' => $workOrder, 'pageClass' => ViewWorkOrder::class])
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$otherDepartment, $otherUnit]);
    }

    public function test_work_order_tabs_need_a_unit_that_can_have_them(): void
    {
        Role::findByName('manager')->givePermissionTo(Permission::findOrCreate('ViewInspections:EquipmentResource', 'web'));
        $accessory = $this->workOrder(Equipment::factory()->accessory()->create(), $this->mechanical);
        $noUnit = $this->workOrder($this->unit(), $this->mechanical);
        $noUnit->forceFill(['wo_eqm_id' => null])->save();
        $this->actingAs($this->mechanicalManager);

        // Accessories have no trips, so no arrival reports, but they are inspected.
        $this->assertFalse(ArrivalReportsRelationManager::canViewForRecord($accessory, ViewWorkOrder::class));
        $this->assertTrue(InspectionsRelationManager::canViewForRecord($accessory, ViewWorkOrder::class));
        $this->assertFalse(ArrivalReportsRelationManager::canViewForRecord($noUnit->fresh(), ViewWorkOrder::class));
        $this->assertFalse(InspectionsRelationManager::canViewForRecord($noUnit->fresh(), ViewWorkOrder::class));
    }

    public function test_the_unit_page_tab_counts_its_arrival_reports(): void
    {
        Mail::fake();
        $unit = $this->unit();
        $this->report($unit);

        $this->assertSame('1', UnitArrivalReportsRelationManager::getBadge($unit, ViewEquipment::class));
    }

    private function createInspectionTable(): void
    {
        Schema::create('maintenance_inspections', function (Blueprint $table): void {
            $table->id();
            $table->string('inspection_no')->nullable();
            $table->string('equipment_prc_code')->nullable();
            $table->string('department_code')->nullable();
            $table->string('department_name')->nullable();
            $table->string('checklist_name')->nullable();
            $table->string('status')->nullable();
            $table->string('requested_by')->nullable();
            $table->dateTime('requested_at')->nullable();
            $table->dateTime('closed_at')->nullable();
        });

        Schema::create('maintenance_inspection_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('maintenance_inspection_id');
            $table->unsignedBigInteger('user_id');
            $table->string('role', 12);
        });
    }

    private function inspection(string $unitCode, string $departmentCode): MaintenanceInspection
    {
        $id = DB::table('maintenance_inspections')->insertGetId([
            'inspection_no' => 'INSP-'.fake()->unique()->numerify('####'),
            'equipment_prc_code' => $unitCode,
            'department_code' => $departmentCode,
            'requested_at' => now(),
        ]);

        return MaintenanceInspection::query()->findOrFail($id);
    }

    public function test_a_new_report_waits_for_every_maintenance_department(): void
    {
        $report = $this->report($unit = $this->unit());

        $this->assertSame($unit->eqm_id, $report->asset_id);
        $this->assertSame('Valenzuela Yard', $report->yard_name);
        $this->assertSame($this->assetAdmin->getKey(), $report->created_by);
        $this->assertEqualsCanonicalizing(
            [$this->mechanical, $this->electrical, $this->preventive],
            $report->responses->pluck('department_id')->all(),
        );
        $this->assertSame([ArrivalReportResponse::PENDING], $report->responses->pluck('status')->unique()->all());
        $this->assertSame('created', $report->logs()->sole()->event);
    }

    public function test_active_maintenance_managers_get_a_bell_and_an_email_and_nobody_else(): void
    {
        Mail::fake();

        $this->report($this->unit());

        $notified = DB::table('notifications')->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $expected = AppUser::query()->whereIn('user_email', ['mia.mech@example.test', 'eli.elec@example.test', 'pat.prev@example.test'])->pluck('user_id')->sort()->values()->all();
        $this->assertSame($expected, $notified);

        Mail::assertQueued(ArrivalReportMail::class, fn (ArrivalReportMail $mail): bool => $mail->hasTo('mia.mech@example.test')
            && $mail->hasTo('eli.elec@example.test')
            && $mail->hasTo('pat.prev@example.test')
            && ! $mail->hasTo('ola.ops@example.test')
            && ! $mail->hasTo('ina.inactive@example.test'));
    }

    public function test_the_shared_maintenance_address_also_gets_the_new_report_email_and_nothing_else(): void
    {
        Mail::fake();

        $report = $this->report($this->unit());

        Mail::assertQueuedCount(1);
        Mail::assertQueued(ArrivalReportMail::class, fn (ArrivalReportMail $mail): bool => $mail->hasTo('maintenance@ravago.com.ph'));
        // With no account behind it, the address gets no bell and cannot answer the report.
        $this->assertSame(3, DB::table('notifications')->count());
        $this->assertFalse(AppUser::query()->where('user_email', 'maintenance@ravago.com.ph')->exists());
        $this->assertCount(3, $report->responses);
    }

    public function test_the_extra_addresses_come_from_the_setting_without_repeats_or_bad_entries(): void
    {
        Mail::fake();
        config(['arrival_reports.emails' => ' Mia.Mech@example.test, extra@example.test,,not-an-email']);

        $this->report($this->unit());

        Mail::assertQueued(ArrivalReportMail::class, function (ArrivalReportMail $mail): bool {
            $addresses = collect($mail->to)->pluck('address')->map(fn (string $address): string => strtolower($address))->sort()->values()->all();

            return $addresses === ['eli.elec@example.test', 'extra@example.test', 'mia.mech@example.test', 'pat.prev@example.test'];
        });
    }

    public function test_a_failing_notification_does_not_stop_the_report_from_saving(): void
    {
        Schema::drop('notifications');
        Mail::fake();

        $report = $this->report($this->unit());

        $this->assertTrue($report->exists);
    }

    public function test_the_form_starts_with_the_latest_unreported_arrival_and_the_lessee_of_its_deployment(): void
    {
        $unit = $this->unit();
        $lessee = Lessee::query()->create(['company_name' => 'Acme Builders']);
        LifecycleLog::query()->create(['asset_id' => $unit->eqm_id, 'action_id' => 'dep', 'status_id' => 'dep', 'lessee_id' => $lessee->id, 'logged_at' => now()->subDays(10)]);
        $older = $this->trip($unit, ['time_out' => now()->subDays(8), 'time_in' => now()->subDays(6)]);
        $latest = $this->trip($unit);

        $defaults = $this->service->defaultsFor($unit);

        $this->assertSame($latest->id, $defaults['asset_movement_id']);
        $this->assertSame($this->yard->id, $defaults['yard_id']);
        $this->assertSame($lessee->id, $defaults['lessee_id']);
        $this->assertSame($latest->time_out->toDateString(), $defaults['pulled_out_at']);
        $this->assertSame($latest->time_in->toDateString(), $defaults['arrived_at']);
        $this->assertNotSame($older->id, $defaults['asset_movement_id']);
    }

    public function test_the_lessee_comes_from_the_latest_deployment_before_the_arrival(): void
    {
        $unit = $this->unit();
        $old = Lessee::query()->create(['company_name' => 'Old Co']);
        $current = Lessee::query()->create(['company_name' => 'Current Co']);
        $later = Lessee::query()->create(['company_name' => 'Deployed After']);
        foreach ([[$old, 10], [$current, 4], [$later, -1]] as [$lessee, $daysAgo]) {
            LifecycleLog::query()->create(['asset_id' => $unit->eqm_id, 'action_id' => 'dep', 'status_id' => 'dep', 'lessee_id' => $lessee->id, 'logged_at' => now()->subDays($daysAgo)->subHours($daysAgo < 0 ? 0 : 5)]);
        }
        $this->trip($unit);

        $this->assertSame($current->id, $this->service->defaultsFor($unit)['lessee_id']);
    }

    public function test_the_lessee_name_is_kept_on_the_report(): void
    {
        $lessee = Lessee::query()->create(['company_name' => 'Acme Builders']);

        $report = $this->report($this->unit(), ['lessee_id' => $lessee->id]);
        $lessee->update(['company_name' => 'Acme Inc.']);

        $this->assertSame('Acme Builders', $report->fresh()->lessee_name);
    }

    public function test_a_trip_can_be_reported_when_pending_or_acknowledged_with_a_time_in_and_no_report(): void
    {
        $unit = $this->unit();
        $pending = $this->trip($unit);
        $acknowledged = $this->trip($unit, ['acknowledged_at' => now(), 'acknowledged_by' => 1, 'time_out' => now()->subDays(9), 'time_in' => now()->subDays(8)]);
        $stillOut = $this->trip($unit, ['time_in' => null, 'time_out' => now()->subDays(20)]);
        $disregarded = $this->trip($unit, ['disregarded_at' => now(), 'disregarded_by' => 1, 'time_out' => now()->subDays(30), 'time_in' => now()->subDays(29)]);

        $this->assertTrue($this->service->canReportTrip($pending));
        $this->assertTrue($this->service->canReportTrip($acknowledged));
        $this->assertFalse($this->service->canReportTrip($stillOut));
        $this->assertFalse($this->service->canReportTrip($disregarded));

        $this->report($unit, ['asset_movement_id' => $pending->id]);

        $this->assertFalse($this->service->canReportTrip($pending->fresh()));
    }

    public function test_a_trip_gets_only_one_report_and_must_belong_to_the_unit(): void
    {
        $unit = $this->unit();
        $trip = $this->trip($unit);
        $this->report($unit, ['asset_movement_id' => $trip->id]);

        $this->expectException(DomainException::class);
        $this->report($unit, ['asset_movement_id' => $trip->id]);
    }

    public function test_a_trip_of_another_unit_is_refused(): void
    {
        $trip = $this->trip($this->unit());

        $this->expectException(DomainException::class);
        $this->report($this->unit(), ['asset_movement_id' => $trip->id]);
    }

    public function test_accessories_have_no_arrival_reports(): void
    {
        $this->expectException(DomainException::class);
        $this->report($this->makeAccessory());
    }

    public function test_the_no_arrival_report_tab_lists_recent_time_ins_without_a_report(): void
    {
        $unit = $this->unit();
        $withReport = $this->trip($unit);
        $this->report($unit, ['asset_movement_id' => $withReport->id]);
        $without = $this->trip($unit, ['time_out' => now()->subDays(6), 'time_in' => now()->subDays(5)]);
        $old = $this->trip($unit, ['time_out' => now()->subDays(41), 'time_in' => now()->subDays(40)]);
        $stillOut = $this->trip($unit, ['time_out' => now()->subDays(2), 'time_in' => null]);

        $ids = AssetMovement::query()->withoutArrivalReport()->pluck('id')->all();

        $this->assertSame([$without->id], $ids);
        $this->assertNotContains($old->id, $ids);
        $this->assertNotContains($stillOut->id, $ids);
    }

    public function test_a_department_can_link_work_orders_it_already_made(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);
        $first = $this->workOrder($unit, $this->mechanical, number: 'WOM001');
        $second = $this->workOrder($unit, $this->mechanical, 'cmp', 'WOM002');

        $this->service->linkWorkOrders($report, $this->mechanical, [$first->wo_id, $second->wo_id], $this->mechanicalManager);

        $answer = $this->answer($report, $this->mechanical);
        $this->assertSame(ArrivalReportResponse::WORK_ORDER, $answer->status);
        $this->assertSame($this->mechanicalManager->getKey(), $answer->responded_by);
        $this->assertSame($report->id, $first->fresh()->wo_arrival_report_id);
        $this->assertSame(ArrivalReportResponse::PENDING, $this->answer($report, $this->electrical)->status);
        $this->assertStringContainsString('WOM001, WOM002', $report->logs()->where('event', 'work_order_linked')->sole()->message);
    }

    public function test_linking_refuses_work_orders_that_do_not_fit(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);
        $otherReport = $this->report($unit);
        $cases = [
            'another unit' => $this->workOrder($this->unit(), $this->mechanical),
            'another department' => $this->workOrder($unit, $this->electrical),
            'cancelled' => $this->workOrder($unit, $this->mechanical, 'cnc'),
            'rejected' => $this->workOrder($unit, $this->mechanical, 'rej'),
        ];
        $linkedElsewhere = $this->workOrder($unit, $this->mechanical);
        $linkedElsewhere->forceFill(['wo_arrival_report_id' => $otherReport->id])->save();
        $cases['linked to another report'] = $linkedElsewhere;

        foreach ($cases as $why => $workOrder) {
            try {
                $this->service->linkWorkOrders($report, $this->mechanical, [$workOrder->wo_id], $this->mechanicalManager);
                $this->fail("Linking a work order of {$why} should be refused.");
            } catch (DomainException) {
                $this->assertNull($workOrder->fresh()->wo_arrival_report_id === $report->id ? $report->id : null, $why);
            }
        }

        $this->assertSame(ArrivalReportResponse::PENDING, $this->answer($report, $this->mechanical)->status);
    }

    public function test_a_work_order_made_from_the_report_is_linked_and_answers_for_its_department(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);
        $workOrder = $this->workOrder($unit, $this->electrical, number: 'WOE001');

        $this->service->recordCreatedWorkOrder($report, $workOrder, $this->electricalManager);

        $this->assertSame(ArrivalReportResponse::WORK_ORDER, $this->answer($report, $this->electrical)->status);
        $this->assertSame($report->id, $workOrder->fresh()->wo_arrival_report_id);
        $this->assertTrue($report->logs()->where('event', 'work_order_created')->exists());
    }

    public function test_not_needed_unlinks_work_orders_without_cancelling_them(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);
        $workOrder = $this->workOrder($unit, $this->mechanical, number: 'WOM001');
        $this->service->linkWorkOrders($report, $this->mechanical, [$workOrder->wo_id], $this->mechanicalManager);

        $this->service->markNotNeeded($report, $this->mechanical, 'Only a loose cap', $this->mechanicalManager);

        $answer = $this->answer($report, $this->mechanical);
        $this->assertSame(ArrivalReportResponse::NOT_NEEDED, $answer->status);
        $this->assertSame('Only a loose cap', $answer->reason);
        $this->assertNull($workOrder->fresh()->wo_arrival_report_id);
        $this->assertSame('inprog', $workOrder->fresh()->wo_status_id);
        $this->assertStringContainsString('WOM001', $report->logs()->where('event', 'not_needed')->sole()->message);
    }

    public function test_the_reason_for_no_work_order_is_optional(): void
    {
        $report = $this->report($this->unit());

        $this->service->markNotNeeded($report, $this->mechanical, '  ', $this->mechanicalManager);
        $this->service->markNotNeeded($report, $this->electrical, null, $this->electricalManager);

        foreach ([$this->mechanical, $this->electrical] as $department) {
            $this->assertSame(ArrivalReportResponse::NOT_NEEDED, $this->answer($report, $department)->status);
            $this->assertNull($this->answer($report, $department)->reason);
        }

        $this->assertSame('No work order needed.', $report->logs()->where('event', 'not_needed')->where('department_id', $this->mechanical)->sole()->message);

        Filament::setCurrentPanel('admin');
        $other = $this->report($this->unit());
        $this->actingAs($this->mechanicalManager);

        Livewire::test(ViewArrivalReport::class, ['record' => $other->getKey()])
            ->callAction('noWorkOrderNeeded')
            ->assertHasNoActionErrors();

        $this->assertSame(ArrivalReportResponse::NOT_NEEDED, $this->answer($other, $this->mechanical)->status);
    }

    public function test_a_manager_can_say_no_work_order_is_needed_for_several_reports_at_once(): void
    {
        Filament::setCurrentPanel('admin');
        $first = $this->report($this->unit());
        $second = $this->report($this->unit());
        $answered = $this->report($unit = $this->unit());
        $workOrder = $this->workOrder($unit, $this->mechanical);
        $this->service->linkWorkOrders($answered, $this->mechanical, [$workOrder->wo_id], $this->mechanicalManager);
        $this->actingAs($this->mechanicalManager);

        Livewire::test(ListArrivalReports::class)
            ->set('activeTab', 'all')
            ->callTableBulkAction('noWorkOrderNeededBulk', [$first, $second, $answered])
            ->assertHasNoTableBulkActionErrors();

        foreach ([$first, $second] as $report) {
            $this->assertSame(ArrivalReportResponse::NOT_NEEDED, $this->answer($report, $this->mechanical)->status);
            $this->assertNull($this->answer($report, $this->mechanical)->reason);
            $this->assertSame(ArrivalReportResponse::PENDING, $this->answer($report, $this->electrical)->status);
        }

        // A report the department already answered keeps its answer and its work order.
        $this->assertSame(ArrivalReportResponse::WORK_ORDER, $this->answer($answered, $this->mechanical)->status);
        $this->assertSame($answered->id, $workOrder->fresh()->wo_arrival_report_id);

        $third = $this->report($this->unit());
        Livewire::test(ListArrivalReports::class)
            ->callTableBulkAction('noWorkOrderNeededBulk', [$third], ['reason' => 'Washed only']);
        $this->assertSame('Washed only', $this->answer($third, $this->mechanical)->reason);

        $this->actingAs($this->assetAdmin);
        Livewire::test(ListArrivalReports::class)->assertTableBulkActionHidden('noWorkOrderNeededBulk');
    }

    public function test_only_the_chosen_departments_receive_the_report(): void
    {
        Mail::fake();
        Filament::setCurrentPanel('admin');

        $report = $this->report($unit = $this->unit(), ['department_ids' => [$this->mechanical]]);

        $this->assertSame([$this->mechanical], $report->responses->pluck('department_id')->all());
        Mail::assertQueued(ArrivalReportMail::class, fn (ArrivalReportMail $mail): bool => $mail->hasTo('mia.mech@example.test') && ! $mail->hasTo('eli.elec@example.test'));
        $this->assertSame([$this->mechanicalManager->getKey()], DB::table('notifications')->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->all());

        $this->assertTrue($this->mechanicalManager->can('view', $report));
        $this->assertTrue($this->mechanicalManager->can('respond', $report));
        $this->assertTrue($this->assetAdmin->can('view', $report));
        $this->assertFalse($this->electricalManager->can('view', $report));
        $this->assertFalse($this->electricalManager->can('respond', $report));

        $this->actingAs($this->electricalManager);
        Livewire::test(ListArrivalReports::class)->set('activeTab', 'all')->assertCanNotSeeTableRecords([$report]);
        $this->assertSame('0', UnitArrivalReportsRelationManager::getBadge($unit, ViewEquipment::class));
        $this->assertNull(ArrivalReportResource::getEloquentQuery()->find($report->getKey()));

        $this->expectException(DomainException::class);
        $this->service->markNotNeeded($report, $this->electrical, null, $this->electricalManager);
    }

    public function test_an_information_only_report_reaches_the_departments_but_asks_nothing_of_them(): void
    {
        Mail::fake();
        Filament::setCurrentPanel('admin');

        $report = $this->report($unit = $this->unit(), ['department_ids' => [$this->mechanical, $this->electrical], 'needs_work_order' => false]);

        $this->assertFalse($report->needs_work_order);
        $this->assertSame([ArrivalReportResponse::FOR_INFO], $report->responses->pluck('status')->unique()->values()->all());
        $this->assertSame('Report created, for information only.', $report->logs()->sole()->message);
        $this->assertSame(0, ArrivalReport::query()->awaitingDepartment()->count());

        Mail::assertQueued(ArrivalReportMail::class, function (ArrivalReportMail $mail): bool {
            $mail->assertSeeInHtml('For your information only. No work order is needed.')->assertDontSeeInHtml('Please make a work order');

            return $mail->hasTo('mia.mech@example.test') && $mail->hasTo('eli.elec@example.test');
        });
        $this->assertStringContainsString('For your information only', DB::table('notifications')->value('data'));

        $this->assertTrue($this->mechanicalManager->can('view', $report));
        $this->assertFalse($this->mechanicalManager->can('respond', $report));

        $workOrder = $this->workOrder($unit, $this->mechanical);
        foreach ([
            fn () => $this->service->markNotNeeded($report, $this->mechanical, null, $this->mechanicalManager),
            fn () => $this->service->linkWorkOrders($report, $this->mechanical, [$workOrder->wo_id], $this->mechanicalManager),
        ] as $answer) {
            try {
                $answer();
                $this->fail('An information only report cannot be answered.');
            } catch (DomainException) {
                $this->assertSame(ArrivalReportResponse::FOR_INFO, $this->answer($report, $this->mechanical)->status);
            }
        }

        // Not even by a super admin, who holds every permission.
        Role::findOrCreate('super_admin', 'web')->givePermissionTo(['ViewAny:ArrivalReportResource', 'View:ArrivalReportResource', 'Respond:ArrivalReportResource']);
        $superAdmin = $this->person('Sam', 'Super', $this->mechanical, 'super_admin');

        foreach ([$this->mechanicalManager, $superAdmin] as $person) {
            $this->actingAs($person);

            Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
                ->assertSee('For information')
                ->assertSee('No need to create work order (info only)')
                ->assertActionHidden('createWorkOrderForReport')
                ->assertActionHidden('workOrderMade')
                ->assertActionHidden('noWorkOrderNeeded');

            $page = new CreateWorkOrder;
            $page->arrivalReportId = $report->getKey();
            $this->assertNull($page->arrivalReport());
        }

        $this->actingAs($this->mechanicalManager);
        Livewire::test(ListArrivalReports::class)
            ->assertCanNotSeeTableRecords([$report])
            ->set('activeTab', 'all')
            ->assertCanSeeTableRecords([$report])
            ->callTableBulkAction('noWorkOrderNeededBulk', [$report]);

        $this->assertSame(ArrivalReportResponse::FOR_INFO, $this->answer($report, $this->mechanical)->status);
    }

    public function test_a_report_can_be_switched_between_information_only_and_needing_a_work_order(): void
    {
        Mail::fake();
        Filament::setCurrentPanel('admin');
        $report = $this->report($this->unit(), ['department_ids' => [$this->mechanical], 'needs_work_order' => false]);
        DB::table('notifications')->delete();
        $this->actingAs($this->assetAdmin);

        // Nobody answers an information only report, so it stays editable.
        $this->assertTrue($report->canBeEdited());

        // Saving the form without touching the choice keeps it.
        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->callAction('editArrivalReport')
            ->assertHasNoActionErrors();
        $this->assertFalse($report->fresh()->needs_work_order);

        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->callAction('editArrivalReport', ['needs_work_order' => 1])
            ->assertHasNoActionErrors();

        $this->assertTrue($report->fresh()->needs_work_order);
        $this->assertSame(ArrivalReportResponse::PENDING, $this->answer($report, $this->mechanical)->status);
        $this->assertTrue($this->mechanicalManager->can('respond', $report->fresh()));
        // Now it asks something of them, so they are told again.
        $this->assertSame([$this->mechanicalManager->getKey()], DB::table('notifications')->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->all());

        DB::table('notifications')->delete();

        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->callAction('editArrivalReport', ['needs_work_order' => 0])
            ->assertHasNoActionErrors();

        $this->assertSame(ArrivalReportResponse::FOR_INFO, $this->answer($report, $this->mechanical)->status);
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_a_report_must_be_sent_to_a_maintenance_department(): void
    {
        $operations = (int) Department::query()->where('dep_code', 'OPS')->value('dep_id');

        foreach ([[], [$operations]] as $departmentIds) {
            try {
                $this->report($this->unit(), ['department_ids' => $departmentIds]);
                $this->fail('The report needs a maintenance department to receive it.');
            } catch (DomainException) {
                $this->assertSame(0, ArrivalReport::query()->count());
            }
        }
    }

    public function test_editing_can_change_who_receives_the_report_and_tells_only_the_new_ones(): void
    {
        Mail::fake();
        Filament::setCurrentPanel('admin');
        $report = $this->report($this->unit(), ['department_ids' => [$this->mechanical]]);
        DB::table('notifications')->delete();
        $this->actingAs($this->assetAdmin);

        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->mountAction('editArrivalReport')
            ->assertActionDataSet(['department_ids' => [$this->mechanical]])
            ->setActionData(['department_ids' => [$this->electrical]])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame([$this->electrical], $report->responses()->pluck('department_id')->all());
        $this->assertSame([$this->electricalManager->getKey()], DB::table('notifications')->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->all());
    }

    public function test_the_unit_on_the_report_page_opens_the_unit_for_whoever_may_see_it(): void
    {
        Filament::setCurrentPanel('admin');
        $unit = $this->unit();
        $report = $this->report($unit);
        $url = EquipmentResource::getUrl('view', ['record' => $unit->eqm_id]);

        foreach (['View:EquipmentResource', 'ViewEquipmentList:EquipmentResource'] as $permission) {
            Role::findByName('asset_admin')->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->assetAdmin);
        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])->assertSeeHtml('href="'.$url.'"');

        $this->actingAs($this->mechanicalManager);
        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->assertSee($unit->eqm_name)
            ->assertDontSeeHtml('href="'.$url.'"');
    }

    public function test_an_answer_can_be_changed_later(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);
        $this->service->markNotNeeded($report, $this->mechanical, 'Nothing to fix', $this->mechanicalManager);
        $workOrder = $this->workOrder($unit, $this->mechanical);

        $this->service->linkWorkOrders($report, $this->mechanical, [$workOrder->wo_id], $this->mechanicalManager);

        $answer = $this->answer($report, $this->mechanical);
        $this->assertSame(ArrivalReportResponse::WORK_ORDER, $answer->status);
        $this->assertNull($answer->reason);
    }

    public function test_only_a_maintenance_department_can_answer(): void
    {
        $report = $this->report($this->unit());
        $operations = Department::query()->where('dep_code', 'OPS')->value('dep_id');

        $this->expectException(DomainException::class);
        $this->service->markNotNeeded($report, (int) $operations, 'Not ours', $this->assetAdmin);
    }

    public function test_a_cancelled_work_order_sends_the_answer_back_to_pending_and_tells_the_managers(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);
        $workOrder = $this->workOrder($unit, $this->mechanical, number: 'WOM001');
        $this->service->linkWorkOrders($report, $this->mechanical, [$workOrder->wo_id], $this->mechanicalManager);
        DB::table('notifications')->delete();

        $workOrder->fresh()->update(['wo_status_id' => 'cnc']);

        $this->assertSame(ArrivalReportResponse::PENDING, $this->answer($report, $this->mechanical)->status);
        $log = $report->logs()->where('event', 'reopened')->sole();
        $this->assertStringContainsString('WOM001 was cancelled', $log->message);
        $this->assertNull($log->user_id);

        $notified = DB::table('notifications')->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->all();
        $this->assertSame([$this->mechanicalManager->getKey()], $notified);
    }

    public function test_a_rejected_work_order_does_the_same(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);
        $workOrder = $this->workOrder($unit, $this->electrical, 'pndwor', 'WOE001');
        $this->service->linkWorkOrders($report, $this->electrical, [$workOrder->wo_id], $this->electricalManager);

        $workOrder->fresh()->update(['wo_status_id' => 'rej']);

        $this->assertSame(ArrivalReportResponse::PENDING, $this->answer($report, $this->electrical)->status);
        $this->assertStringContainsString('rejected', $report->logs()->where('event', 'reopened')->sole()->message);
    }

    public function test_another_active_work_order_keeps_the_answer(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);
        $first = $this->workOrder($unit, $this->mechanical);
        $second = $this->workOrder($unit, $this->mechanical);
        $this->service->linkWorkOrders($report, $this->mechanical, [$first->wo_id, $second->wo_id], $this->mechanicalManager);

        $first->fresh()->update(['wo_status_id' => 'cnc']);

        $this->assertSame(ArrivalReportResponse::WORK_ORDER, $this->answer($report, $this->mechanical)->status);
        $this->assertFalse($report->logs()->where('event', 'reopened')->exists());

        $second->fresh()->update(['wo_status_id' => 'cnc']);

        $this->assertSame(ArrivalReportResponse::PENDING, $this->answer($report, $this->mechanical)->status);
    }

    public function test_other_changes_to_a_work_order_do_not_reopen_the_answer(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);
        $workOrder = $this->workOrder($unit, $this->mechanical);
        $this->service->linkWorkOrders($report, $this->mechanical, [$workOrder->wo_id], $this->mechanicalManager);

        foreach (['rca', 'pca', 'cmp'] as $status) {
            $workOrder->fresh()->update(['wo_status_id' => $status]);
        }

        $this->assertSame(ArrivalReportResponse::WORK_ORDER, $this->answer($report, $this->mechanical)->status);
    }

    public function test_cancelling_after_the_department_said_not_needed_changes_nothing(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);
        $workOrder = $this->workOrder($unit, $this->mechanical);
        $this->service->linkWorkOrders($report, $this->mechanical, [$workOrder->wo_id], $this->mechanicalManager);
        $this->service->markNotNeeded($report, $this->mechanical, 'Not needed after all', $this->mechanicalManager);

        $workOrder->fresh()->update(['wo_status_id' => 'cnc']);

        $this->assertSame(ArrivalReportResponse::NOT_NEEDED, $this->answer($report, $this->mechanical)->status);
    }

    public function test_a_report_can_be_edited_only_until_the_first_department_answers(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);

        $this->service->update($report, ['report_date' => now()->toDateString(), 'operator_name' => 'Pedro', 'damages' => 'Dented bucket'], $this->assetAdmin);
        $this->assertSame('Pedro', $report->fresh()->operator_name);
        $this->assertTrue($report->logs()->where('event', 'edited')->exists());

        $this->service->markNotNeeded($report, $this->mechanical, 'Nothing', $this->mechanicalManager);
        $this->assertFalse($report->fresh()->canBeEdited());

        try {
            $this->service->update($report, ['report_date' => now()->toDateString(), 'operator_name' => 'Too late'], $this->assetAdmin);
            $this->fail('A report that has been answered cannot be edited.');
        } catch (DomainException) {
            $this->assertSame('Pedro', $report->fresh()->operator_name);
        }
    }

    public function test_the_report_can_be_edited_again_when_every_answer_is_back_to_pending(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);
        $workOrder = $this->workOrder($unit, $this->mechanical);
        $this->service->linkWorkOrders($report, $this->mechanical, [$workOrder->wo_id], $this->mechanicalManager);
        $this->assertFalse($report->canBeEdited());

        $workOrder->fresh()->update(['wo_status_id' => 'cnc']);

        $this->assertTrue($report->fresh()->canBeEdited());
    }

    public function test_the_history_cannot_be_changed_or_deleted(): void
    {
        $log = $this->report($this->unit())->logs()->sole();

        try {
            $log->update(['message' => 'Tampered']);
            $this->fail('A history entry cannot be changed.');
        } catch (RuntimeException) {
            $this->assertSame('Report created.', $log->fresh()->message);
        }

        $this->expectException(RuntimeException::class);
        $log->delete();
    }

    public function test_who_may_do_what(): void
    {
        $report = $this->report($this->unit());
        $ops = AppUser::query()->where('user_email', 'ola.ops@example.test')->sole();

        $this->assertTrue($this->assetAdmin->can('create', ArrivalReport::class));
        $this->assertTrue($this->assetAdmin->can('update', $report));
        $this->assertFalse($this->assetAdmin->can('respond', $report));
        $this->assertFalse($this->mechanicalManager->can('create', ArrivalReport::class));
        $this->assertTrue($this->mechanicalManager->can('respond', $report));
        $this->assertTrue($this->mechanicalManager->can('view', $report));
        $this->assertFalse($ops->can('respond', $report), 'A manager of a department that is not a maintenance department cannot answer.');
        $this->assertFalse($this->assetAdmin->can('delete', $report));
    }

    public function test_an_arrival_report_is_kept_when_dates_are_missing(): void
    {
        Carbon::setTestNow('2026-12-09 10:00:00');

        $report = $this->report($this->unit(), ['pulled_out_at' => null]);

        $this->assertNull($report->pulled_out_at);
        $this->assertSame(0, ArrivalReportLog::query()->where('event', 'reopened')->count());
    }

    public function test_the_asset_team_makes_a_report_from_the_arrival_reports_menu(): void
    {
        Mail::fake();
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->assetAdmin);
        $unit = $this->unit();

        Livewire::test(ListArrivalReports::class)
            ->callAction('newArrivalReport', ['asset_id' => $unit->eqm_id])
            ->assertHasActionErrors(['department_ids' => 'required', 'needs_work_order' => 'required']);

        Livewire::test(ListArrivalReports::class)
            ->callAction('newArrivalReport', [
                'asset_id' => $unit->eqm_id,
                'department_ids' => [$this->mechanical],
                'needs_work_order' => true,
                'report_date' => now()->toDateString(),
                'operator_name' => 'Juan',
                'pulled_out_at' => now()->subDays(2)->toDateString(),
                'arrived_at' => now()->toDateString(),
                'yard_id' => $this->yard->id,
                'damages' => 'Cracked mirror',
                'reported_by_name' => 'Juan',
            ])
            ->assertHasNoActionErrors();

        $report = ArrivalReport::query()->sole();
        $this->assertSame('Cracked mirror', $report->damages);
        $this->assertSame(now()->subDays(2)->toDateString(), $report->pulled_out_at->toDateString());
        $this->assertSame(now()->toDateString(), $report->arrived_at->toDateString());
        $this->assertSame('date', Schema::getColumnType('arrival_reports', 'pulled_out_at'));
        $this->assertSame('date', Schema::getColumnType('arrival_reports', 'arrived_at'));
        $this->assertSame($this->assetAdmin->getKey(), $report->created_by);
        $this->assertSame([$this->mechanical], $report->responses->pluck('department_id')->all());
    }

    public function test_the_trip_button_makes_a_report_for_that_trip(): void
    {
        Mail::fake();
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->assetAdmin);
        $unit = $this->unit();
        $trip = $this->trip($unit);

        Livewire::test(ListAssetMovements::class)
            ->mountTableAction('createArrivalReport', $trip)
            ->assertTableActionDataSet(['asset_id' => $unit->eqm_id, 'asset_movement_id' => $trip->id])
            ->setTableActionData(['operator_name' => 'Juan', 'reported_by_name' => 'Juan', 'yard_id' => $this->yard->id, 'department_ids' => [$this->mechanical], 'needs_work_order' => true])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertSame($trip->id, ArrivalReport::query()->sole()->asset_movement_id);

        Livewire::test(ListAssetMovements::class)
            ->assertTableActionHidden('createArrivalReport', $trip->fresh());
    }

    public function test_a_person_without_the_create_permission_does_not_get_the_button(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->mechanicalManager);
        $trip = $this->trip($this->unit());

        Livewire::test(ListAssetMovements::class)
            ->assertTableActionHidden('createArrivalReport', $trip);
    }

    public function test_a_manager_answers_for_their_own_department_on_the_report_page(): void
    {
        Filament::setCurrentPanel('admin');
        $unit = $this->unit();
        $report = $this->report($unit);
        $workOrder = $this->workOrder($unit, $this->mechanical, number: 'WOM001');
        $this->actingAs($this->mechanicalManager);

        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->callAction('workOrderMade', ['work_order_ids' => [$workOrder->wo_id]])
            ->assertHasNoActionErrors();

        $this->assertSame(ArrivalReportResponse::WORK_ORDER, $this->answer($report, $this->mechanical)->status);
        $this->assertSame(ArrivalReportResponse::PENDING, $this->answer($report, $this->electrical)->status);

        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->callAction('noWorkOrderNeeded', ['reason' => 'Fixed on site'])
            ->assertHasNoActionErrors();

        $this->assertSame(ArrivalReportResponse::NOT_NEEDED, $this->answer($report, $this->mechanical)->status);
    }

    public function test_the_create_work_order_page_opens_from_a_report(): void
    {
        Filament::setCurrentPanel('admin');
        $unit = $this->unit();
        $report = $this->report($unit);
        Permission::findOrCreate('Create:WorkOrderResource', 'web');
        Permission::findOrCreate('ViewAny:WorkOrderResource', 'web');
        Role::findByName('manager')->givePermissionTo(['Create:WorkOrderResource', 'ViewAny:WorkOrderResource']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->mechanicalManager);
        $this->createWorkOrderFormTables();
        $technician = $this->person('Tim', 'Tech', $this->mechanical, 'technician');
        DB::table('priorities')->insert(['prio_id' => 1, 'prio_name' => 'Normal']);
        Mail::fake();

        Livewire::withQueryParams(['arrival_report' => $report->getKey()])
            ->test(CreateWorkOrder::class)
            ->assertSuccessful()
            ->assertSchemaStateSet(['wo_eqm_id' => $unit->eqm_id])
            ->assertSee($unit->eqm_name)
            ->fillForm(['wo_prio_id' => 1, 'worker_ids' => [$technician->user_id]])
            ->call('create')
            ->assertHasNoFormErrors();

        $workOrder = WorkOrder::query()->sole();

        $this->assertSame($unit->eqm_id, (int) $workOrder->wo_eqm_id);
        $this->assertSame($report->id, (int) $workOrder->wo_arrival_report_id);
        $this->assertSame(ArrivalReportResponse::WORK_ORDER, $this->answer($report, $this->mechanical)->status);
    }

    private function createWorkOrderFormTables(): void
    {
        Role::findOrCreate('technician', 'web');

        Schema::create('priorities', function (Blueprint $table): void {
            $table->id('prio_id');
            $table->string('prio_name');
        });

        Schema::create('statuses', function (Blueprint $table): void {
            $table->string('status_id')->primary();
            $table->string('status_title')->nullable();
        });

        Schema::create('actions', function (Blueprint $table): void {
            $table->string('a_id')->primary();
            $table->string('a_past_tense')->nullable();
        });

        Schema::create('work_order_assignments', function (Blueprint $table): void {
            $table->unsignedBigInteger('woa_wo_id');
            $table->unsignedBigInteger('woa_worker_id');
        });

        Schema::create('work_order_logs', function (Blueprint $table): void {
            $table->id('wol_id');
            $table->unsignedBigInteger('wol_wo_id');
            $table->string('wol_a_id');
            $table->string('wol_status_id');
            $table->string('wol_a_log')->nullable();
            $table->string('wol_status_log')->nullable();
            $table->unsignedBigInteger('wol_by')->nullable();
            $table->dateTime('wol_dt')->nullable();
        });

        Schema::table('work_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('wo_prio_id')->nullable();
            $table->unsignedBigInteger('wo_created_by')->nullable();
            $table->dateTime('wo_requested_dt')->nullable();
            $table->string('wo_work_type', 2)->nullable();
            $table->string('wo_critical_type', 2)->nullable();
            $table->text('wo_attachments')->nullable();
        });
    }

    public function test_the_report_page_reloads_after_an_answer(): void
    {
        Filament::setCurrentPanel('admin');
        $unit = $this->unit();
        $report = $this->report($unit);
        $workOrder = $this->workOrder($unit, $this->mechanical, number: 'WOM001');
        $url = ArrivalReportResource::getUrl('view', ['record' => $report]);
        $this->actingAs($this->mechanicalManager);

        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->callAction('workOrderMade', ['work_order_ids' => [$workOrder->wo_id]])
            ->assertRedirect($url);

        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->callAction('noWorkOrderNeeded', ['reason' => 'Fixed on site'])
            ->assertRedirect($url);
    }

    public function test_a_department_manager_sees_only_their_own_departments_answer(): void
    {
        Filament::setCurrentPanel('admin');
        $report = $this->report($this->unit());
        $this->service->markNotNeeded($report, $this->electrical, 'Wiring is fine', $this->electricalManager);
        $this->actingAs($this->mechanicalManager);

        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->assertSee("Your department's answer")
            ->assertDontSee('Answers by department')
            ->assertSee('Mechanical')
            ->assertDontSee('Electrical')
            ->assertDontSee('Preventive')
            ->assertDontSee('Wiring is fine');

        Livewire::test(ListArrivalReports::class)
            ->assertTableColumnExists('department_'.$this->mechanical)
            ->assertTableColumnDoesNotExist('department_'.$this->electrical)
            ->assertTableColumnDoesNotExist('department_'.$this->preventive);

        Livewire::test(LogsRelationManager::class, ['ownerRecord' => $report, 'pageClass' => ViewArrivalReport::class])
            ->assertCanSeeTableRecords($report->logs()->whereNull('department_id')->get())
            ->assertCanNotSeeTableRecords($report->logs()->where('department_id', $this->electrical)->get());
    }

    public function test_the_asset_team_sees_every_departments_answer(): void
    {
        Filament::setCurrentPanel('admin');
        $report = $this->report($this->unit());
        $this->service->markNotNeeded($report, $this->electrical, 'Wiring is fine', $this->electricalManager);
        $this->actingAs($this->assetAdmin);

        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->assertSee('Answers by department')
            ->assertSee('Mechanical')
            ->assertSee('Electrical')
            ->assertSee('Preventive')
            ->assertSee('Wiring is fine');

        Livewire::test(ListArrivalReports::class)
            ->assertTableColumnExists('department_'.$this->mechanical)
            ->assertTableColumnExists('department_'.$this->electrical);

        Livewire::test(LogsRelationManager::class, ['ownerRecord' => $report, 'pageClass' => ViewArrivalReport::class])
            ->assertCanSeeTableRecords($report->logs()->get());
    }

    public function test_a_managers_waiting_tab_lists_only_reports_their_department_has_not_answered(): void
    {
        Filament::setCurrentPanel('admin');
        $answered = $this->report($this->unit());
        $waiting = $this->report($this->unit());
        $this->service->markNotNeeded($answered, $this->mechanical, 'Nothing', $this->mechanicalManager);
        $this->actingAs($this->mechanicalManager);

        Livewire::test(ListArrivalReports::class)
            ->assertCanSeeTableRecords([$waiting])
            ->assertCanNotSeeTableRecords([$answered]);
    }

    public function test_the_report_page_shows_its_details_with_the_labels_beside_the_values(): void
    {
        $report = $this->report($this->unit());
        $this->actingAs($this->assetAdmin);
        $livewire = new class extends Component implements HasSchemas
        {
            use InteractsWithSchemas;

            public function render(): string
            {
                return '';
            }
        };

        $schema = ArrivalReportInfolist::configure(FilamentSchema::make($livewire)->record($report));
        $sections = collect($schema->getComponents(withHidden: true))
            ->filter(fn ($component): bool => $component instanceof Section);

        $this->assertEmpty(array_filter(
            $schema->getFlatComponents(withHidden: true),
            fn ($component): bool => $component instanceof RepeatableEntry,
        ));

        $this->assertCount(2, $sections);

        foreach ($sections as $section) {
            $this->assertTrue($section->hasInlineLabel(), "The {$section->getHeading()} section has its labels above the values.");
        }
    }

    public function test_the_asset_team_cannot_answer_for_a_department(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->assetAdmin);
        $report = $this->report($this->unit());

        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->assertActionHidden('noWorkOrderNeeded')
            ->assertActionHidden('workOrderMade')
            ->assertActionVisible('editArrivalReport');
    }

    public function test_the_edit_button_is_gone_once_a_department_has_answered(): void
    {
        Filament::setCurrentPanel('admin');
        $report = $this->report($this->unit());
        $this->service->markNotNeeded($report, $this->mechanical, 'Nothing', $this->mechanicalManager);
        $this->actingAs($this->assetAdmin);

        Livewire::test(ViewArrivalReport::class, ['record' => $report->getKey()])
            ->assertActionHidden('editArrivalReport');
    }

    public function test_the_work_order_form_starts_from_the_report_only_for_the_department_that_may_answer(): void
    {
        $unit = $this->unit();
        $report = $this->report($unit);

        $page = new CreateWorkOrder;
        $page->arrivalReportId = $report->getKey();

        $this->actingAs($this->mechanicalManager);
        $this->assertSame($report->getKey(), $page->arrivalReport()?->getKey());

        $this->actingAs($this->assetAdmin);
        $this->assertNull($page->arrivalReport());

        $page->arrivalReportId = 9999;
        $this->actingAs($this->mechanicalManager);
        $this->assertNull($page->arrivalReport());
    }
}
