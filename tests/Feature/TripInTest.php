<?php

namespace Tests\Feature;

use App\Enums\LifecycleStatus;
use App\Filament\Resources\AssetMovements\Pages\ViewAssetMovement;
use App\Filament\Resources\Equipment\Pages\ViewEquipment;
use App\Filament\Resources\EquipmentMovements\Pages\ListEquipmentMovements;
use App\Filament\Resources\EquipmentMovements\Pages\ViewEquipmentMovement;
use App\Models\AppUser;
use App\Models\ArrivalReport;
use App\Models\AssetMovement;
use App\Models\Equipment;
use App\Models\EquipmentMovement;
use App\Models\Lessee;
use App\Models\LifecycleLog;
use App\Models\Location;
use App\Policies\EquipmentPolicy;
use App\Services\Lifecycle\TripInService;
use App\Services\Rfid\MovementRecorder;
use Carbon\Carbon;
use DomainException;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * A deployed equipment unit that times in goes to Trip In by itself, then the asset team verifies it (Available) or rejects it (back to Deployed).
 */
class TripInTest extends TripStatusTestCase
{
    public function test_a_deployed_unit_that_times_in_at_the_yard_goes_to_trip_in_there(): void
    {
        $unit = $this->unit('dep');
        $this->deployedAt($unit, '2026-12-01 08:00:00');

        $this->timeInTrip($unit, '2026-12-05 17:00:00');

        $unit->refresh();
        $this->assertSame('tin', $unit->lifecycle_status_id);
        $this->assertSame($this->yard->id, $unit->location_id);

        $log = LifecycleLog::query()->where('action_id', 'tin')->sole();
        $this->assertSame('tin', $log->status_id);
        $this->assertSame($this->yard->id, $log->deploy_to_loc_id);
        $this->assertSame('Valenzuela Yard', $log->deploy_to_loc_name);
        $this->assertNull($log->performed_by);
        $this->assertSame('System', $log->performed_by_name);
    }

    public function test_a_scanner_time_in_does_the_same(): void
    {
        $unit = $this->unit('dep');
        $this->deployedAt($unit, '2026-12-01 08:00:00');
        $tag = $this->makeTag($unit, 'AAA1');

        app(MovementRecorder::class)->record([
            $this->scan($tag, 'OUT', '2026-12-02 08:00:00'),
            $this->scan($tag, 'IN', '2026-12-05 17:30:00'),
        ]);

        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);
    }

    public function test_a_time_in_typed_onto_an_open_trip_does_the_same(): void
    {
        $unit = $this->unit('dep');
        $this->deployedAt($unit, '2026-12-01 08:00:00');
        $trip = AssetMovement::query()->create(['asset_id' => $unit->eqm_id, 'time_out' => '2026-12-02 08:00:00', 'yard_out_id' => $this->otherYard->id]);

        $this->assertSame('dep', $unit->refresh()->lifecycle_status_id);

        $trip->update(['time_in' => '2026-12-05 17:00:00', 'yard_in_id' => $this->yard->id]);

        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);
    }

    public function test_a_time_in_at_another_yard_changes_nothing_when_limited_to_the_listed_yards(): void
    {
        $unit = $this->unit('dep');
        $this->deployedAt($unit, '2026-12-01 08:00:00');

        $this->timeInTrip($unit, '2026-12-05 17:00:00', $this->otherYard->id);

        $this->assertSame('dep', $unit->refresh()->lifecycle_status_id);
        $this->assertSame(0, LifecycleLog::query()->where('action_id', 'tin')->count());
    }

    public function test_a_hand_typed_time_in_at_any_yard_puts_the_unit_in_trip_in_there_by_default(): void
    {
        config(['asset_movements.available_yard_ids' => []]);
        $unit = $this->unit('dep');
        $this->deployedAt($unit, '2026-12-01 08:00:00');

        $this->timeInTrip($unit, '2026-12-05 17:00:00', $this->otherYard->id);

        $unit->refresh();
        $this->assertSame('tin', $unit->lifecycle_status_id);
        $this->assertSame($this->otherYard->id, $unit->location_id);
        $this->assertSame('Navotas', LifecycleLog::query()->where('action_id', 'tin')->sole()->deploy_to_loc_name);
    }

    public function test_a_manual_in_form_saves_the_chosen_yard_and_the_unit_goes_there(): void
    {
        config(['asset_movements.available_yard_ids' => []]);
        $unit = $this->unit('dep');
        $trip = AssetMovement::query()->create(['asset_id' => $unit->eqm_id, 'time_out' => '2026-12-02 08:00:00', 'yard_out_id' => $this->yard->id]);

        Carbon::setTestNow('2026-12-06 09:00:00');
        $trip->recordManualIn(Carbon::parse('2026-12-05 17:00:00'), $this->makeUser()->user_id, 'Returned to Navotas', $this->otherYard->id);

        $this->assertSame($this->otherYard->id, $trip->fresh()->yard_in_id);
        $this->assertSame($this->otherYard->id, $unit->refresh()->location_id);
        $this->assertSame('tin', $unit->lifecycle_status_id);
    }

    public function test_units_that_are_not_deployed_stay_as_they_are(): void
    {
        foreach (['udmt', 'ret', 'dsp', 'idle'] as $status) {
            $unit = $this->unit($status);

            $this->timeInTrip($unit, '2026-12-05 17:00:00');

            $this->assertSame($status, $unit->refresh()->lifecycle_status_id);
            $this->assertSame($this->otherYard->id, $unit->location_id);
        }

        $this->assertSame(0, LifecycleLog::query()->count());
    }

    public function test_a_service_vehicle_keeps_its_status_but_its_location_follows_the_time_in(): void
    {
        $vehicle = Equipment::factory()->serviceVehicle()->create(['lifecycle_status_id' => 'dep', 'location_id' => $this->otherYard->id]);

        $this->timeInTrip($vehicle, '2026-12-05 17:00:00');

        $this->assertSame('dep', $vehicle->refresh()->lifecycle_status_id);
        $this->assertSame($this->yard->id, $vehicle->location_id);
        $this->assertSame(0, LifecycleLog::query()->count());
    }

    public function test_a_service_vehicle_with_no_location_gets_the_yard_it_timed_in_at(): void
    {
        $vehicle = Equipment::factory()->serviceVehicle()->create(['lifecycle_status_id' => 'idle', 'location_id' => null]);

        $this->timeInTrip($vehicle, '2026-12-05 17:00:00');

        $this->assertSame($this->yard->id, $vehicle->refresh()->location_id);
    }

    public function test_a_time_in_typed_by_hand_for_a_service_vehicle_sets_its_location_to_the_yard_chosen(): void
    {
        $vehicle = Equipment::factory()->serviceVehicle()->create(['lifecycle_status_id' => 'idle', 'location_id' => null]);
        $trip = AssetMovement::query()->create(['asset_id' => $vehicle->eqm_id, 'time_out' => '2026-12-05 08:00:00', 'yard_out_id' => $this->yard->id]);

        $trip->recordManualIn(Carbon::parse('2026-12-05 17:00:00'), $this->assetAdmin()->user_id, 'Scanner was down', $this->otherYard->id);

        $this->assertSame($this->otherYard->id, $vehicle->refresh()->location_id);
        $this->assertSame('idle', $vehicle->lifecycle_status_id);
    }

    public function test_an_older_or_disregarded_time_in_does_not_move_a_service_vehicle(): void
    {
        $vehicle = Equipment::factory()->serviceVehicle()->create(['lifecycle_status_id' => 'idle', 'location_id' => $this->otherYard->id]);
        AssetMovement::query()->create(['asset_id' => $vehicle->eqm_id, 'time_out' => '2026-12-06 08:00:00', 'yard_out_id' => $this->yard->id]);

        $this->timeInTrip($vehicle, '2026-12-05 17:00:00');

        $this->assertSame($this->otherYard->id, $vehicle->refresh()->location_id, 'It has gone out again since, so an older time in must not place it.');

        $other = Equipment::factory()->serviceVehicle()->create(['lifecycle_status_id' => 'idle', 'location_id' => $this->otherYard->id]);
        AssetMovement::query()->create([
            'asset_id' => $other->eqm_id,
            'time_out' => '2026-12-04 08:00:00',
            'time_in' => '2026-12-05 17:00:00',
            'yard_in_id' => $this->yard->id,
            'disregarded_at' => now(),
        ]);

        $this->assertSame($this->otherYard->id, $other->refresh()->location_id);
    }

    public function test_a_unit_deployed_again_after_the_time_in_is_not_changed(): void
    {
        $unit = $this->unit('dep');
        $this->deployedAt($unit, '2026-12-06 08:00:00');

        $this->timeInTrip($unit, '2026-12-05 17:00:00');

        $this->assertSame('dep', $unit->refresh()->lifecycle_status_id);
        $this->assertSame(1, LifecycleLog::query()->count());
    }

    public function test_a_unit_with_no_deployment_log_is_still_brought_back(): void
    {
        $unit = $this->unit('dep');

        $this->timeInTrip($unit, '2026-12-05 17:00:00');

        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);
    }

    public function test_a_disregarded_trip_changes_nothing(): void
    {
        $unit = $this->unit('dep');

        AssetMovement::query()->create([
            'asset_id' => $unit->eqm_id,
            'time_out' => '2026-12-04 08:00:00',
            'time_in' => '2026-12-05 17:00:00',
            'yard_in_id' => $this->yard->id,
            'disregarded_at' => now(),
        ]);

        $this->assertSame('dep', $unit->refresh()->lifecycle_status_id);
    }

    public function test_saving_the_trip_again_does_not_repeat_the_change(): void
    {
        $unit = $this->unit('dep');
        $trip = $this->timeInTrip($unit, '2026-12-05 17:00:00');

        $trip->update(['acknowledgement_remarks' => 'ok']);

        $this->assertSame(1, LifecycleLog::query()->where('action_id', 'tin')->count());
    }

    public function test_a_late_time_in_for_an_old_trip_does_not_bring_back_a_unit_that_went_out_again(): void
    {
        $unit = $this->unit('dep');
        $this->deployedAt($unit, '2026-12-01 08:00:00');
        $old = AssetMovement::query()->create(['asset_id' => $unit->eqm_id, 'time_out' => '2026-12-02 08:00:00']);
        AssetMovement::query()->create(['asset_id' => $unit->eqm_id, 'time_out' => '2026-12-06 08:00:00']);

        $old->update(['time_in' => '2026-12-04 17:00:00', 'yard_in_id' => $this->yard->id]);

        $this->assertSame('dep', $unit->refresh()->lifecycle_status_id);
    }

    public function test_the_catch_up_command_previews_then_puts_units_that_already_came_back_in_trip_in(): void
    {
        config(['asset_movements.available_yard_ids' => []]);
        $back = $this->unit('dep');
        $this->deployedAt($back, '2026-12-01 08:00:00');
        $stillOut = $this->unit('dep');
        $this->deployedAt($stillOut, '2026-12-01 08:00:00');
        $returnedEarlier = $this->unit('dep');
        $this->deployedAt($returnedEarlier, '2026-12-06 08:00:00');

        // Trips saved without the model events, as they were before Trip In existed.
        AssetMovement::withoutEvents(function () use ($back, $stillOut, $returnedEarlier): void {
            $this->timeInTrip($back, '2026-12-05 17:00:00');
            AssetMovement::query()->create(['asset_id' => $stillOut->eqm_id, 'time_out' => '2026-12-04 08:00:00']);
            $this->timeInTrip($returnedEarlier, '2026-12-05 17:00:00');
        });

        $this->artisan('assets:trip-status-catch-up')
            ->expectsOutputToContain('0 unit(s) would go to Trip Out and 1 to Trip In')
            ->assertSuccessful();
        $this->assertSame('dep', $back->refresh()->lifecycle_status_id);

        $this->artisan('assets:trip-status-catch-up', ['--execute' => true, '--force' => true])
            ->expectsOutputToContain('0 unit(s) put in Trip Out and 1 in Trip In')
            ->assertSuccessful();

        $this->assertSame('tin', $back->refresh()->lifecycle_status_id);
        $this->assertSame($this->yard->id, $back->location_id);
        $this->assertSame('dep', $stillOut->refresh()->lifecycle_status_id);
        $this->assertSame('dep', $returnedEarlier->refresh()->lifecycle_status_id);

        $this->artisan('assets:trip-status-catch-up')
            ->expectsOutputToContain('Nothing to do')
            ->assertSuccessful();
    }

    public function test_the_catch_up_command_also_places_service_vehicles_that_already_timed_in(): void
    {
        config(['asset_movements.available_yard_ids' => []]);
        $vehicle = Equipment::factory()->serviceVehicle()->create(['lifecycle_status_id' => 'idle', 'location_id' => null]);

        AssetMovement::withoutEvents(fn () => $this->timeInTrip($vehicle, '2026-12-05 17:00:00'));

        $this->artisan('assets:trip-status-catch-up')
            ->expectsOutputToContain('1 service vehicle(s) would get their yard as location')
            ->assertSuccessful();
        $this->assertNull($vehicle->refresh()->location_id);

        $this->artisan('assets:trip-status-catch-up', ['--execute' => true, '--force' => true])
            ->expectsOutputToContain('1 service vehicle(s) got their location')
            ->assertSuccessful();

        $this->assertSame($this->yard->id, $vehicle->refresh()->location_id);
        $this->assertSame('idle', $vehicle->lifecycle_status_id);
    }

    public function test_a_service_vehicle_is_deployed_without_a_lessee_but_equipment_still_needs_one(): void
    {
        $this->actingAsPageUser(['Deploy:EquipmentResource', 'ViewServiceVehicleList:EquipmentResource']);
        $site = Location::create(['name' => 'Subic Site']);

        Filament::setCurrentResourceConfigurationKey('service-vehicles');
        $vehicle = Equipment::factory()->serviceVehicle()->create(['lifecycle_status_id' => 'idle', 'location_id' => $this->yard->id]);
        Livewire::test(ViewEquipment::class, ['record' => $vehicle->getKey()])
            ->callAction('deploy', ['location_id' => $site->id])
            ->assertHasNoFormErrors();

        $this->assertSame('dep', $vehicle->refresh()->lifecycle_status_id);
        $this->assertNull(LifecycleLog::query()->where('asset_id', $vehicle->eqm_id)->sole()->lessee_id);

        Filament::setCurrentResourceConfigurationKey('equipment');
        $unit = Equipment::factory()->equipment()->create(['lifecycle_status_id' => 'idle', 'location_id' => $this->yard->id]);
        Livewire::test(ViewEquipment::class, ['record' => $unit->getKey()])
            ->callAction('deploy', ['location_id' => $site->id])
            ->assertHasFormErrors(['lessee_id' => 'required']);

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
    }
    // ---- verify / reject ------------------------------------------------------------------------------

    /**
     * A unit deployed to a site with a lessee that has just timed in at the yard.
     *
     * @return array{0: Equipment, 1: AssetMovement, 2: Location, 3: Lessee}
     */
    private function unitInTripIn(): array
    {
        $site = Location::create(['name' => 'NAIA Site']);
        $lessee = Lessee::query()->create(['company_name' => 'NAIA TERMINAL']);
        $unit = $this->unit('dep');
        $unit->update(['location_id' => $site->id]);
        LifecycleLog::query()->create([
            'asset_id' => $unit->eqm_id,
            'action_id' => 'dep',
            'status_id' => 'dep',
            'deploy_to_loc_id' => $site->id,
            'lessee_id' => $lessee->id,
            'logged_at' => Carbon::parse('2026-12-01 08:00:00'),
        ]);

        $trip = $this->timeInTrip($unit, '2026-12-05 17:00:00');
        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);

        return [$unit, $trip, $site, $lessee];
    }

    public function test_verifying_a_trip_in_makes_the_unit_available_where_it_timed_in(): void
    {
        [$unit] = $this->unitInTripIn();
        $admin = $this->assetAdmin();

        $report = app(TripInService::class)->verify($unit, 'Arrived in good condition', $admin);

        $this->assertNull($report);
        $unit->refresh();
        $this->assertSame('idle', $unit->lifecycle_status_id);
        $this->assertSame($this->yard->id, $unit->location_id);

        $log = LifecycleLog::query()->where('action_id', 'vtin')->sole();
        $this->assertSame('idle', $log->status_id);
        $this->assertSame($this->yard->id, $log->deploy_to_loc_id);
        $this->assertSame('Arrived in good condition', $log->remarks);
        $this->assertSame($admin->getKey(), $log->performed_by);
        $this->assertSame(0, ArrivalReport::query()->count());
    }

    public function test_verifying_can_create_the_arrival_report_in_the_same_step(): void
    {
        Mail::fake();
        [$unit, $trip, , $lessee] = $this->unitInTripIn();

        $report = app(TripInService::class)->verify($unit, 'OK', $this->assetAdmin(), [
            'asset_movement_id' => $trip->id,
            'report_date' => '2026-12-06',
            'lessee_id' => $lessee->id,
            'operator_name' => 'Juan',
            'arrived_at' => '2026-12-05 17:00:00',
            'yard_id' => $this->yard->id,
            'damages' => 'Cracked mirror',
            'reported_by_name' => 'Juan',
        ]);

        $this->assertNotNull($report);
        $this->assertSame($trip->id, $report->asset_movement_id);
        $this->assertSame($unit->eqm_id, $report->asset_id);
        $this->assertSame('Cracked mirror', $report->damages);
        $this->assertSame(1, $report->responses()->count());
        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
    }

    public function test_a_failing_arrival_report_leaves_the_unit_in_trip_in(): void
    {
        [$unit] = $this->unitInTripIn();
        $otherTrip = $this->timeInTrip($this->unit('idle'), '2026-12-05 17:00:00');

        try {
            app(TripInService::class)->verify($unit, 'OK', $this->assetAdmin(), [
                'asset_movement_id' => $otherTrip->id,
                'report_date' => '2026-12-06',
                'operator_name' => 'Juan',
                'arrived_at' => '2026-12-05 17:00:00',
                'yard_id' => $this->yard->id,
                'reported_by_name' => 'Juan',
            ]);
            $this->fail('A report for another unit\'s trip must be refused.');
        } catch (DomainException) {
        }

        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);
        $this->assertSame(0, LifecycleLog::query()->where('action_id', 'vtin')->count());
        $this->assertSame(0, ArrivalReport::query()->count());
    }

    public function test_rejecting_a_trip_in_puts_the_unit_back_where_it_was_deployed(): void
    {
        [$unit, $trip, $site, $lessee] = $this->unitInTripIn();
        $admin = $this->assetAdmin();

        app(TripInService::class)->reject($unit, 'Wrong scan, still at the site', $admin);

        $unit->refresh();
        $this->assertSame('dep', $unit->lifecycle_status_id);
        $this->assertSame($site->id, $unit->location_id);
        $this->assertSame('NAIA TERMINAL', $unit->currentLesseeName());

        $log = LifecycleLog::query()->where('action_id', 'rtin')->sole();
        $this->assertSame('dep', $log->status_id);
        $this->assertSame($site->id, $log->deploy_to_loc_id);
        $this->assertSame($lessee->id, $log->lessee_id);
        $this->assertSame('Wrong scan, still at the site', $log->remarks);
        $this->assertSame($admin->getKey(), $log->performed_by);

        // Saving the same trip again does not put it back in Trip In.
        $trip->update(['time_in' => '2026-12-05 17:05:00']);
        $this->assertSame('dep', $unit->refresh()->lifecycle_status_id);
    }

    public function test_a_unit_not_in_trip_in_cannot_be_verified_or_rejected(): void
    {
        $unit = $this->unit('dep');
        $admin = $this->assetAdmin();

        foreach (['verify', 'reject'] as $method) {
            try {
                app(TripInService::class)->{$method}($unit, 'x', $admin);
                $this->fail("{$method} must be refused");
            } catch (DomainException) {
            }
        }

        $this->assertSame('dep', $unit->refresh()->lifecycle_status_id);
        $this->assertSame(0, LifecycleLog::query()->count());
    }

    public function test_only_the_asset_team_may_verify_or_reject_and_only_a_unit_in_trip_in(): void
    {
        [$unit] = $this->unitInTripIn();
        $policy = new EquipmentPolicy;
        $admin = $this->assetAdmin();
        $other = $this->makeUser('No', 'Rights');

        $this->assertTrue($policy->verifyTripIn($admin, $unit));
        $this->assertTrue($policy->rejectTripIn($admin, $unit));
        $this->assertFalse($policy->verifyTripIn($other, $unit));
        $this->assertFalse($policy->rejectTripIn($other, $unit));

        $available = $this->unit('idle');
        $this->assertFalse($policy->verifyTripIn($admin, $available));
        $this->assertFalse($policy->rejectTripIn($admin, $available));
    }

    public function test_a_unit_in_trip_in_is_made_available_through_verification_not_set_to_available(): void
    {
        [$unit] = $this->unitInTripIn();
        $admin = $this->assetAdmin();
        $admin->givePermissionTo(Permission::findOrCreate('SetToIdle:EquipmentResource', 'web'));

        $this->assertFalse((new EquipmentPolicy)->setToIdle($admin->refresh(), $unit));
    }

    public function test_the_permissions_go_to_the_asset_team_roles(): void
    {
        foreach (['super_admin', 'asset_admin', 'asset_manager'] as $role) {
            $this->assertTrue(Role::findByName($role, 'web')->hasPermissionTo('VerifyTripIn:EquipmentResource'));
            $this->assertTrue(Role::findByName($role, 'web')->hasPermissionTo('RejectTripIn:EquipmentResource'));
        }

        $this->assertFalse(Role::findByName('manager', 'web')->hasPermissionTo('VerifyTripIn:EquipmentResource'));
        $this->assertSame('Trip In', DB::table('statuses')->where('status_id', LifecycleStatus::TripIn->value)->value('status_title'));
    }

    public function test_the_verify_button_on_the_unit_page_makes_it_available(): void
    {
        Mail::fake();
        [$unit, $trip] = $this->unitInTripIn();
        $this->actingAsPageUser();

        Livewire::test(ViewEquipment::class, ['record' => $unit->getKey()])
            ->assertActionVisible('verifyTripIn')
            ->assertActionVisible('rejectTripIn')
            ->callAction('verifyTripIn', [
                'remarks' => 'Checked at the gate',
                'with_arrival_report' => true,
                'arrival_report' => [
                    'operator_name' => 'Juan',
                    'reported_by_name' => 'Juan',
                    'damages' => 'None',
                ],
            ])
            ->assertHasNoFormErrors();

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
        $this->assertSame('Checked at the gate', LifecycleLog::query()->where('action_id', 'vtin')->sole()->remarks);
        $this->assertSame($trip->id, ArrivalReport::query()->sole()->asset_movement_id);
    }

    public function test_the_reject_button_on_the_unit_page_needs_a_reason(): void
    {
        [$unit, , $site] = $this->unitInTripIn();
        $this->actingAsPageUser();

        Livewire::test(ViewEquipment::class, ['record' => $unit->getKey()])
            ->callAction('rejectTripIn', ['reason' => ''])
            ->assertHasFormErrors(['reason' => 'required']);

        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);

        Livewire::test(ViewEquipment::class, ['record' => $unit->getKey()])
            ->callAction('rejectTripIn', ['reason' => 'Wrong scan'])
            ->assertHasNoFormErrors()
            ->assertNotified(Notification::make()->title('Trip in rejected')->body('The unit is now Deployed.')->success());

        $this->assertSame('dep', $unit->refresh()->lifecycle_status_id);
        $this->assertSame($site->id, $unit->location_id);
    }

    public function test_the_time_in_on_equipment_movements_has_the_verify_and_reject_buttons(): void
    {
        (require base_path('database/migrations/2026_12_10_090000_create_equipment_movements_view.php'))->up();
        [$unit, $trip] = $this->unitInTripIn();
        $this->actingAsPageUser(['ViewAny:AssetMovementResource', 'View:AssetMovementResource']);
        $in = EquipmentMovement::query()->where('direction', 'in')->sole();
        $out = EquipmentMovement::query()->where('direction', 'out')->sole();

        Livewire::test(ViewEquipmentMovement::class, ['record' => $out->id])
            ->assertActionHidden('verifyTripIn')
            ->assertActionHidden('rejectTripIn');

        Livewire::test(ViewEquipmentMovement::class, ['record' => $in->id])
            ->assertActionVisible('rejectTripIn')
            ->callAction('verifyTripIn', ['remarks' => 'Checked at the gate', 'with_arrival_report' => false])
            ->assertHasNoFormErrors();

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
        $this->assertSame('Checked at the gate', LifecycleLog::query()->where('action_id', 'vtin')->sole()->remarks);

        // Once verified, the buttons are gone.
        Livewire::test(ViewEquipmentMovement::class, ['record' => $in->id])
            ->assertActionHidden('verifyTripIn');
    }

    public function test_the_verify_button_on_an_equipment_movements_row_verifies_the_trip_in(): void
    {
        (require base_path('database/migrations/2026_12_10_090000_create_equipment_movements_view.php'))->up();
        [$unit] = $this->unitInTripIn();
        $this->actingAsPageUser(['ViewAny:AssetMovementResource', 'View:AssetMovementResource']);
        $in = EquipmentMovement::query()->where('direction', 'in')->sole();
        $out = EquipmentMovement::query()->where('direction', 'out')->sole();

        Livewire::test(ListEquipmentMovements::class)
            ->assertActionHidden(TestAction::make('verifyTripIn')->table($out))
            ->assertActionVisible(TestAction::make('rejectTripIn')->table($in))
            ->callAction(TestAction::make('verifyTripIn')->table($in), ['remarks' => 'OK', 'with_arrival_report' => false])
            ->assertHasNoActionErrors();

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
    }

    public function test_the_for_verification_tab_lists_only_time_ins_waiting_in_trip_in(): void
    {
        (require base_path('database/migrations/2026_12_10_090000_create_equipment_movements_view.php'))->up();
        [$waiting, $trip] = $this->unitInTripIn();
        $older = AssetMovement::query()->create(['asset_id' => $waiting->eqm_id, 'time_out' => '2026-11-01 08:00:00', 'time_in' => '2026-11-02 08:00:00', 'yard_in_id' => $this->yard->id]);
        $available = $this->unit('idle');
        $this->timeInTrip($available, '2026-12-05 17:00:00');
        $this->actingAsPageUser(['ViewAny:AssetMovementResource', 'View:AssetMovementResource']);

        $expected = EquipmentMovement::query()->where('asset_movement_id', $trip->id)->where('direction', 'in')->get();
        $this->assertCount(1, $expected);
        $this->assertSame($expected->modelKeys(), EquipmentMovement::query()->forVerification()->get()->modelKeys());

        Livewire::test(ListEquipmentMovements::class)
            ->set('activeTab', 'for_verification')
            ->assertCanSeeTableRecords($expected)
            ->assertCountTableRecords(1)
            ->assertSee('Trip In');

        app(TripInService::class)->verify($waiting, 'OK', AppUser::query()->firstOrFail());
        $this->assertSame(0, EquipmentMovement::query()->forVerification()->count());
        $this->assertNotNull($older);
    }

    public function test_an_older_time_in_does_not_get_the_buttons(): void
    {
        (require base_path('database/migrations/2026_12_10_090000_create_equipment_movements_view.php'))->up();
        [$unit, $latest] = $this->unitInTripIn();
        $older = AssetMovement::query()->create(['asset_id' => $unit->eqm_id, 'time_out' => '2026-11-01 08:00:00', 'time_in' => '2026-11-02 08:00:00', 'yard_in_id' => $this->yard->id]);
        $this->actingAsPageUser(['ViewAny:AssetMovementResource', 'View:AssetMovementResource']);

        $olderIn = EquipmentMovement::query()->where('asset_movement_id', $older->id)->where('direction', 'in')->sole();

        Livewire::test(ViewEquipmentMovement::class, ['record' => $olderIn->id])
            ->assertActionHidden('verifyTripIn')
            ->assertActionHidden('rejectTripIn');
        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);
    }

    public function test_the_trip_page_has_the_reject_button(): void
    {
        [$unit, $trip, $site] = $this->unitInTripIn();
        $this->actingAsPageUser(['ViewAny:AssetMovementResource', 'View:AssetMovementResource']);

        Livewire::test(ViewAssetMovement::class, ['record' => $trip->id])
            ->assertActionVisible('verifyTripIn')
            ->callAction('rejectTripIn', ['reason' => 'Wrong scan'])
            ->assertHasNoFormErrors();

        $this->assertSame('dep', $unit->refresh()->lifecycle_status_id);
        $this->assertSame($site->id, $unit->location_id);
    }
}
