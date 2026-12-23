<?php

namespace Tests\Feature;

use App\Enums\LifecycleStatus;
use App\Filament\Resources\EquipmentMovements\Pages\ListEquipmentMovements;
use App\Filament\Resources\EquipmentMovements\Pages\ViewEquipmentMovement;
use App\Models\AssetMovement;
use App\Models\Equipment;
use App\Models\EquipmentMovement;
use App\Models\Lessee;
use App\Models\LifecycleLog;
use App\Models\Location;
use App\Policies\EquipmentPolicy;
use App\Services\Lifecycle\TripInService;
use App\Services\Lifecycle\TripOutService;
use App\Services\Rfid\MovementRecorder;
use Carbon\Carbon;
use DomainException;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/**
 * An equipment unit that was in the yard and times out goes to Trip Out by itself, then the asset team verifies why it
 * left (a deployment: Deployed at the site with the lessee; a yard transfer: Available at the other yard; transit:
 * Available, still of its yard) or rejects it (back to its previous status).
 */
class TripOutTest extends TripStatusTestCase
{
    private function timeOutTrip(Equipment $unit, string $timeOut): AssetMovement
    {
        return AssetMovement::query()->create([
            'asset_id' => $unit->eqm_id,
            'time_out' => Carbon::parse($timeOut),
            'yard_out_id' => $this->yard->id,
        ]);
    }

    private function madeAvailableAt(Equipment $unit, string $when): void
    {
        LifecycleLog::query()->create([
            'asset_id' => $unit->eqm_id,
            'action_id' => 'sidle',
            'status_id' => 'idle',
            'deploy_to_loc_id' => $this->yard->id,
            'logged_at' => Carbon::parse($when),
        ]);
    }

    /**
     * @return array{0: Equipment, 1: AssetMovement}
     */
    private function unitInTripOut(): array
    {
        $unit = $this->unit('idle');
        $this->madeAvailableAt($unit, '2026-12-01 08:00:00');
        $trip = $this->timeOutTrip($unit, '2026-12-05 08:00:00');
        $this->assertSame('tout', $unit->refresh()->lifecycle_status_id);

        return [$unit, $trip];
    }

    public function test_an_available_unit_that_times_out_goes_to_trip_out(): void
    {
        $unit = $this->unit('idle');
        $this->madeAvailableAt($unit, '2026-12-01 08:00:00');

        $this->timeOutTrip($unit, '2026-12-05 08:00:00');

        $unit->refresh();
        $this->assertSame('tout', $unit->lifecycle_status_id);
        $this->assertSame($this->otherYard->id, $unit->location_id);

        $log = LifecycleLog::query()->where('action_id', 'tout')->sole();
        $this->assertSame('tout', $log->status_id);
        $this->assertSame('System', $log->performed_by_name);
        $this->assertNull($log->performed_by);
        $this->assertSame('2026-12-05 08:00:00', $log->logged_at->format('Y-m-d H:i:s'));
    }

    public function test_a_scanner_time_out_does_the_same_and_a_unit_in_trip_in_also_goes_to_trip_out(): void
    {
        $available = $this->unit('idle');
        $back = $this->unit('tin');
        $availableTag = $this->makeTag($available, 'AAA1');
        $backTag = $this->makeTag($back, 'BBB1');

        app(MovementRecorder::class)->record([
            $this->scan($availableTag, 'OUT', '2026-12-05 08:00:00'),
            $this->scan($backTag, 'OUT', '2026-12-05 08:10:00'),
        ]);

        $this->assertSame('tout', $available->refresh()->lifecycle_status_id);
        $this->assertSame('tout', $back->refresh()->lifecycle_status_id);
    }

    public function test_other_units_and_old_or_complete_trips_change_nothing(): void
    {
        foreach (['ret', 'dsp'] as $status) {
            $this->timeOutTrip($this->unit($status), '2026-12-05 08:00:00');
        }
        $vehicle = Equipment::factory()->serviceVehicle()->create(['lifecycle_status_id' => 'idle']);
        $this->timeOutTrip($vehicle, '2026-12-05 08:00:00');

        $madeAvailableLater = $this->unit('idle');
        $this->madeAvailableAt($madeAvailableLater, '2026-12-06 08:00:00');
        $this->timeOutTrip($madeAvailableLater, '2026-12-05 08:00:00');

        $alreadyBack = $this->unit('idle');
        AssetMovement::query()->create(['asset_id' => $alreadyBack->eqm_id, 'time_out' => '2026-12-05 08:00:00', 'time_in' => '2026-12-05 17:00:00', 'yard_in_id' => $this->yard->id]);

        $this->assertSame(0, LifecycleLog::query()->where('action_id', 'tout')->count());
        $this->assertSame('idle', $vehicle->refresh()->lifecycle_status_id);
        $this->assertSame('idle', $madeAvailableLater->refresh()->lifecycle_status_id);
        $this->assertSame('tin', $alreadyBack->refresh()->lifecycle_status_id, 'its newest reading is the time in');
    }

    public function test_verifying_a_deployment_makes_the_unit_deployed_with_its_site_and_lessee(): void
    {
        [$unit] = $this->unitInTripOut();
        $site = Location::create(['name' => 'NAIA Site']);
        $lessee = Lessee::query()->create(['company_name' => 'NAIA TERMINAL']);
        $admin = $this->assetAdmin();

        app(TripOutService::class)->verify($unit, ['purpose' => 'deployment', 'location_id' => $site->id, 'lessee_id' => $lessee->id, 'remarks' => 'Crane job'], $admin);

        $unit->refresh();
        $this->assertSame('dep', $unit->lifecycle_status_id);
        $this->assertSame($site->id, $unit->location_id);
        $this->assertSame('NAIA TERMINAL', $unit->currentLesseeName());

        $log = LifecycleLog::query()->where('action_id', 'vtout')->sole();
        $this->assertSame('dep', $log->status_id);
        $this->assertSame($site->id, $log->deploy_to_loc_id);
        $this->assertSame($lessee->id, $log->lessee_id);
        $this->assertSame('Crane job', $log->remarks);
        $this->assertSame($admin->getKey(), $log->performed_by);

        // When it comes back it goes to Trip In, and rejecting that goes back to this deployment.
        Carbon::setTestNow(now()->addMinute());
        $trip = $this->timeInTrip($unit, now()->addHour()->format('Y-m-d H:i:s'));
        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);
        app(TripInService::class)->reject($unit, 'Wrong scan', $admin);
        $this->assertSame('dep', $unit->refresh()->lifecycle_status_id);
        $this->assertSame($site->id, $unit->location_id);
        $this->assertNotNull($trip);
    }

    public function test_verifying_a_yard_transfer_makes_the_unit_available_at_the_other_yard(): void
    {
        [$unit] = $this->unitInTripOut();
        $navotas = Location::create(['name' => 'Navotas Yard']);

        app(TripOutService::class)->verify($unit, ['purpose' => 'yard_transfer', 'location_id' => $navotas->id, 'remarks' => 'Parking'], $this->assetAdmin());

        $unit->refresh();
        $this->assertSame('idle', $unit->lifecycle_status_id);
        $this->assertSame($navotas->id, $unit->location_id);
        $this->assertNull($unit->currentLesseeName());

        $log = LifecycleLog::query()->where('action_id', 'vtout')->sole();
        $this->assertSame('idle', $log->status_id);
        $this->assertSame('Navotas Yard', $log->deploy_to_loc_name);
        $this->assertNull($log->lessee_id);
    }

    public function test_verifying_transit_makes_the_unit_available_without_moving_it_to_that_place(): void
    {
        [$unit, $trip] = $this->unitInTripOut();
        $yard = $unit->location_id;
        $supplier = Location::create(['name' => 'Supplier Warehouse']);

        app(TripOutService::class)->verify($unit, ['purpose' => 'transit', 'location_id' => $supplier->id, 'remarks' => 'Got accessories'], $this->assetAdmin());

        $unit->refresh();
        $this->assertSame('idle', $unit->lifecycle_status_id);
        $this->assertSame($yard, $unit->location_id);
        $this->assertNull($unit->currentLesseeName());

        $log = LifecycleLog::query()->where('action_id', 'vtout')->sole();
        $this->assertSame('idle', $log->status_id);
        $this->assertSame('Supplier Warehouse', $log->deploy_to_loc_name);
        $this->assertNull($log->lessee_id);
        $this->assertSame('Transit: Got accessories', $log->remarks);
        $this->assertSame('Transit: Got accessories', $trip->refresh()->out_check_remarks);
    }

    public function test_a_unit_back_from_transit_goes_to_trip_in_and_stays_of_its_yard_when_rejected(): void
    {
        [$unit] = $this->unitInTripOut();
        $supplier = Location::create(['name' => 'Supplier Warehouse']);
        $admin = $this->assetAdmin();
        app(TripOutService::class)->verify($unit, ['purpose' => 'transit', 'location_id' => $supplier->id, 'remarks' => 'Got accessories'], $admin);

        $this->travelTo('2026-12-05 17:00:00');
        $this->timeInTrip($unit, '2026-12-05 17:00:00');
        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);

        app(TripInService::class)->reject($unit, 'Wrong scan', $admin);

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
        $this->assertNotSame($supplier->id, $unit->location_id);
    }

    public function test_a_deployment_needs_its_site_and_lessee(): void
    {
        [$unit] = $this->unitInTripOut();

        foreach ([
            ['purpose' => 'deployment', 'location_id' => $this->yard->id, 'remarks' => 'x'],
            ['purpose' => 'yard_transfer', 'remarks' => 'x'],
            ['purpose' => 'transit', 'remarks' => 'x'],
            ['purpose' => 'other', 'location_id' => $this->yard->id, 'remarks' => 'x'],
        ] as $data) {
            try {
                app(TripOutService::class)->verify($unit, $data, $this->assetAdmin());
                $this->fail('Incomplete details must be refused');
            } catch (DomainException) {
            }
        }

        $this->assertSame('tout', $unit->refresh()->lifecycle_status_id);
    }

    public function test_rejecting_a_trip_out_puts_the_unit_back_to_its_previous_status(): void
    {
        [$unit] = $this->unitInTripOut();

        app(TripOutService::class)->reject($unit, 'Did not leave', $this->assetAdmin());

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
        $log = LifecycleLog::query()->where('action_id', 'rtout')->sole();
        $this->assertSame('idle', $log->status_id);
        $this->assertSame('Did not leave', $log->remarks);

        $fromTripIn = $this->unit('tin');
        LifecycleLog::query()->create(['asset_id' => $fromTripIn->eqm_id, 'action_id' => 'dep', 'status_id' => 'dep', 'deploy_to_loc_id' => $this->otherYard->id, 'logged_at' => '2026-11-30 08:00:00']);
        LifecycleLog::query()->create(['asset_id' => $fromTripIn->eqm_id, 'action_id' => 'tin', 'status_id' => 'tin', 'logged_at' => '2026-12-01 08:00:00']);
        $this->timeOutTrip($fromTripIn, '2026-12-05 08:00:00');
        $this->assertSame('tout', $fromTripIn->refresh()->lifecycle_status_id);

        // The time in before it was never confirmed, so it goes back to what a person last confirmed.
        app(TripOutService::class)->reject($fromTripIn, 'Wrong scan', $this->assetAdmin());
        $this->assertSame('dep', $fromTripIn->refresh()->lifecycle_status_id);
    }

    public function test_a_unit_still_in_trip_out_that_comes_back_goes_to_trip_in_and_rejecting_that_makes_it_available_in_the_yard(): void
    {
        [$unit, $trip] = $this->unitInTripOut();

        $trip->update(['time_in' => '2026-12-05 17:00:00', 'yard_in_id' => $this->yard->id]);

        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);

        $status = app(TripInService::class)->reject($unit, 'Wrong scan', $this->assetAdmin());

        $unit->refresh();
        $this->assertSame(LifecycleStatus::Idle, $status);
        $this->assertSame('idle', $unit->lifecycle_status_id);
        $this->assertSame($this->yard->id, $unit->location_id);

        $log = LifecycleLog::query()->where('action_id', 'rtin')->sole();
        $this->assertSame('idle', $log->status_id);
        $this->assertSame($this->yard->id, $log->deploy_to_loc_id);
    }

    public function test_rejecting_after_repeated_gate_readings_still_makes_the_parked_unit_available(): void
    {
        $this->travelTo('2026-12-05 08:00:00');
        [$unit, $trip] = $this->unitInTripOut();

        $this->travelTo('2026-12-05 09:00:00');
        $trip->update(['time_in' => '2026-12-05 09:00:00', 'yard_in_id' => $this->yard->id]);

        $this->travelTo('2026-12-05 10:00:00');
        $again = $this->timeOutTrip($unit, '2026-12-05 10:00:00');
        $this->assertSame('tout', $unit->refresh()->lifecycle_status_id);

        $this->travelTo('2026-12-05 10:30:00');
        $again->update(['time_in' => '2026-12-05 10:30:00', 'yard_in_id' => $this->yard->id]);
        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);

        app(TripInService::class)->reject($unit, 'Wrong scan', $this->assetAdmin());

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
    }

    public function test_rejecting_after_repeated_gate_readings_keeps_a_deployed_unit_deployed(): void
    {
        $lessee = Lessee::query()->create(['company_name' => 'NAIA TERMINAL']);
        $unit = $this->unit('dep');
        LifecycleLog::query()->create([
            'asset_id' => $unit->eqm_id,
            'action_id' => 'dep',
            'status_id' => 'dep',
            'deploy_to_loc_id' => $this->otherYard->id,
            'lessee_id' => $lessee->id,
            'logged_at' => '2026-12-01 08:00:00',
        ]);

        $this->travelTo('2026-12-05 09:00:00');
        $this->timeInTrip($unit, '2026-12-05 09:00:00');

        $this->travelTo('2026-12-05 10:00:00');
        $again = $this->timeOutTrip($unit, '2026-12-05 10:00:00');
        $this->travelTo('2026-12-05 10:30:00');
        $again->update(['time_in' => '2026-12-05 10:30:00', 'yard_in_id' => $this->yard->id]);
        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);

        app(TripInService::class)->reject($unit, 'Wrong scan', $this->assetAdmin());

        $unit->refresh();
        $this->assertSame('dep', $unit->lifecycle_status_id);
        $this->assertSame($this->otherYard->id, $unit->location_id);
        $this->assertSame($lessee->id, LifecycleLog::query()->where('action_id', 'rtin')->sole()->lessee_id);
    }

    public function test_a_parked_unit_with_no_history_is_available_after_rejecting_its_gate_readings(): void
    {
        $unit = $this->unit('idle');
        $trip = $this->timeOutTrip($unit, '2026-12-05 08:00:00');
        $trip->update(['time_in' => '2026-12-05 17:00:00', 'yard_in_id' => $this->yard->id]);
        $this->assertSame('tin', $unit->refresh()->lifecycle_status_id);

        app(TripInService::class)->reject($unit, 'Wrong scan', $this->assetAdmin());

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
    }

    public function test_only_the_asset_team_may_verify_or_reject_and_deploy_or_available_wait_for_verification(): void
    {
        [$unit] = $this->unitInTripOut();
        $policy = new EquipmentPolicy;
        $admin = $this->assetAdmin();
        $admin->givePermissionTo(Permission::findOrCreate('Deploy:EquipmentResource', 'web'), Permission::findOrCreate('SetToIdle:EquipmentResource', 'web'));
        $admin->refresh();

        $this->assertTrue($policy->verifyTripOut($admin, $unit));
        $this->assertTrue($policy->rejectTripOut($admin, $unit));
        $this->assertFalse($policy->verifyTripOut($this->makeUser('No', 'Rights'), $unit));
        $this->assertFalse($policy->deploy($admin, $unit));
        $this->assertFalse($policy->setToIdle($admin, $unit));
        $this->assertFalse($policy->verifyTripOut($admin, $this->unit('idle')));
    }

    public function test_the_time_out_on_equipment_movements_is_verified_with_the_form(): void
    {
        [$unit, $trip] = $this->unitInTripOut();
        $site = Location::create(['name' => 'NAIA Site']);
        $lessee = Lessee::query()->create(['company_name' => 'NAIA TERMINAL']);
        $this->actingAsPageUser(['ViewAny:AssetMovementResource', 'View:AssetMovementResource', 'VerifyTripOut:EquipmentResource', 'RejectTripOut:EquipmentResource']);
        $out = EquipmentMovement::query()->sole();

        Livewire::test(ListEquipmentMovements::class)
            ->set('activeTab', 'for_verification')
            ->assertCanSeeTableRecords([$out])
            ->assertActionVisible(TestAction::make('verifyTripOut')->table($out))
            ->assertActionHidden(TestAction::make('verifyTripIn')->table($out));

        Livewire::test(ViewEquipmentMovement::class, ['record' => $out->id])
            ->assertActionVisible('rejectTripOut')
            ->callAction('verifyTripOut', ['purpose' => 'deployment', 'remarks' => 'Crane job'])
            ->assertHasFormErrors(['deploy_to_id' => 'required', 'lessee_id' => 'required']);

        $this->assertSame('tout', $unit->refresh()->lifecycle_status_id);

        Livewire::test(ViewEquipmentMovement::class, ['record' => $out->id])
            ->callAction('verifyTripOut', ['purpose' => 'deployment', 'deploy_to_id' => $site->id, 'lessee_id' => $lessee->id, 'remarks' => 'Crane job'])
            ->assertHasNoFormErrors();

        $unit->refresh();
        $this->assertSame('dep', $unit->lifecycle_status_id);
        $this->assertSame($site->id, $unit->location_id);
        $this->assertSame(0, EquipmentMovement::query()->forVerification()->count());
        $this->assertNotNull($trip);
    }

    public function test_a_yard_transfer_from_the_list_row(): void
    {
        [$unit] = $this->unitInTripOut();
        $navotas = Location::create(['name' => 'Navotas Yard']);
        $this->actingAsPageUser(['ViewAny:AssetMovementResource', 'View:AssetMovementResource', 'VerifyTripOut:EquipmentResource']);
        $out = EquipmentMovement::query()->sole();

        Livewire::test(ListEquipmentMovements::class)
            ->callAction(TestAction::make('verifyTripOut')->table($out), ['purpose' => 'yard_transfer', 'transfer_to_id' => $navotas->id, 'remarks' => 'Parking'])
            ->assertHasNoActionErrors();

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
        $this->assertSame($navotas->id, $unit->location_id);
    }

    public function test_transit_is_offered_and_verified_from_the_list_row(): void
    {
        [$unit] = $this->unitInTripOut();
        $yard = $unit->location_id;
        $supplier = Location::create(['name' => 'Supplier Warehouse']);
        $this->actingAsPageUser(['ViewAny:AssetMovementResource', 'View:AssetMovementResource', 'VerifyTripOut:EquipmentResource']);
        $out = EquipmentMovement::query()->sole();

        Livewire::test(ListEquipmentMovements::class)
            ->mountAction(TestAction::make('verifyTripOut')->table($out))
            ->assertMountedActionModalSee(['Transit / Passing through', 'Goes to or passes a place, with no assigned work.'])
            ->setActionData(['purpose' => 'transit'])
            ->assertMountedActionModalSee('Where did it go?')
            ->assertMountedActionModalDontSee('Lessee')
            ->setActionData(['remarks' => 'Got accessories'])
            ->callMountedAction()
            ->assertHasFormErrors(['transit_to_id' => 'required']);

        Livewire::test(ListEquipmentMovements::class)
            ->callAction(TestAction::make('verifyTripOut')->table($out), ['purpose' => 'transit', 'transit_to_id' => $supplier->id, 'remarks' => 'Got accessories'])
            ->assertHasNoActionErrors()
            ->assertNotified('Trip out verified');

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
        $this->assertSame($yard, $unit->location_id);
    }

    public function test_the_catch_up_command_puts_available_units_that_are_out_in_trip_out(): void
    {
        $out = $this->unit('idle');
        $since = $this->unit('idle');

        AssetMovement::withoutEvents(function () use ($out, $since): void {
            $this->timeOutTrip($out, '2026-11-01 08:00:00');
            $this->timeOutTrip($since, '2026-12-05 08:00:00');
        });

        $this->artisan('assets:trip-status-catch-up', ['--since' => '2026-12-01'])
            ->expectsOutputToContain('1 unit(s) would go to Trip Out and 0 to Trip In')
            ->assertSuccessful();

        $this->artisan('assets:trip-status-catch-up', ['--execute' => true, '--force' => true])
            ->expectsOutputToContain('2 unit(s) put in Trip Out and 0 in Trip In')
            ->assertSuccessful();

        $this->assertSame('tout', $out->refresh()->lifecycle_status_id);
        $this->assertSame('tout', $since->refresh()->lifecycle_status_id);
    }
}
