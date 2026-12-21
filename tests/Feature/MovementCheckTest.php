<?php

namespace Tests\Feature;

use App\Filament\Resources\Equipment\Pages\ViewEquipment;
use App\Filament\Resources\Equipment\RelationManagers\LifecycleLogsRelationManager;
use App\Filament\Resources\EquipmentMovements\Pages\ListEquipmentMovements;
use App\Filament\Resources\EquipmentMovements\Pages\ViewEquipmentMovement;
use App\Models\AssetMovement;
use App\Models\Equipment;
use App\Models\EquipmentMovement;
use App\Models\Lessee;
use App\Models\LifecycleLog;
use App\Models\Location;
use App\Services\Lifecycle\TripInService;
use App\Services\Lifecycle\TripOutService;
use Carbon\Carbon;
use DomainException;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Every time out and time in of an equipment unit is checked on its own (Waiting, then Verified or Rejected), even
 * after the unit moved again. The unit's status follows its newest reading.
 */
class MovementCheckTest extends TripStatusTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_21_100000_add_checks_to_asset_movements.php';

    private function out(Equipment $unit, string $when): AssetMovement
    {
        return AssetMovement::query()->create(['asset_id' => $unit->eqm_id, 'time_out' => Carbon::parse($when), 'yard_out_id' => $this->yard->id]);
    }

    private function comeBack(AssetMovement $trip, string $when): AssetMovement
    {
        $trip->update(['time_in' => Carbon::parse($when), 'yard_in_id' => $this->yard->id]);

        return $trip;
    }

    private function confirmed(Equipment $unit, string $action, string $status, string $when, ?int $locationId = null, ?int $lesseeId = null): void
    {
        LifecycleLog::query()->create([
            'asset_id' => $unit->eqm_id,
            'action_id' => $action,
            'status_id' => $status,
            'deploy_to_loc_id' => $locationId ?? $this->yard->id,
            'lessee_id' => $lesseeId,
            'logged_at' => Carbon::parse($when),
        ]);
    }

    private function statusOf(Equipment $unit): string
    {
        return $unit->refresh()->lifecycle_status_id;
    }

    /**
     * A parked unit that timed out (waiting) and came back (waiting), nothing checked yet.
     *
     * @return array{0: Equipment, 1: AssetMovement}
     */
    private function wentOutAndCameBack(): array
    {
        $unit = $this->unit('idle');
        $this->confirmed($unit, 'sidle', 'idle', '2026-12-01 08:00:00');
        $trip = $this->comeBack($this->out($unit, '2026-12-05 08:00:00'), '2026-12-06 17:00:00');

        return [$unit, $trip];
    }

    public function test_each_time_out_and_time_in_of_equipment_waits_to_be_checked(): void
    {
        [, $trip] = $this->wentOutAndCameBack();

        $trip->refresh();
        $this->assertSame('waiting', $trip->out_check);
        $this->assertSame('waiting', $trip->in_check);
    }

    public function test_a_service_vehicle_has_nothing_to_check(): void
    {
        $vehicle = Equipment::factory()->serviceVehicle()->create(['lifecycle_status_id' => 'idle']);

        $trip = $this->comeBack($this->out($vehicle, '2026-12-05 08:00:00'), '2026-12-06 17:00:00')->refresh();

        $this->assertNull($trip->out_check);
        $this->assertNull($trip->in_check);
    }

    public function test_the_status_follows_the_newest_reading_whatever_it_was_before(): void
    {
        $deployed = $this->unit('dep');
        $this->out($deployed, '2026-12-05 08:00:00');
        $this->assertSame('tout', $this->statusOf($deployed));

        foreach (['idle', 'udmt'] as $status) {
            $unit = $this->unit($status);
            $this->timeInTrip($unit, '2026-12-05 17:00:00');
            $this->assertSame('tin', $this->statusOf($unit), "a unit that was {$status}");
        }

        foreach (['ret', 'dsp'] as $status) {
            $unit = $this->unit($status);
            $trip = $this->timeInTrip($unit, '2026-12-05 17:00:00');
            $this->assertSame($status, $this->statusOf($unit));
            $this->assertSame('waiting', $trip->refresh()->in_check);
        }
    }

    public function test_verifying_an_older_time_out_records_it_and_leaves_the_status(): void
    {
        [$unit, $trip] = $this->wentOutAndCameBack();
        $site = Location::create(['name' => 'NAIA Site']);
        $lessee = Lessee::query()->create(['company_name' => 'NAIA TERMINAL']);
        $admin = $this->assetAdmin();

        app(TripOutService::class)->verify($unit, ['purpose' => 'deployment', 'location_id' => $site->id, 'lessee_id' => $lessee->id, 'remarks' => 'Crane job'], $admin, $trip);

        $this->assertSame('tin', $this->statusOf($unit));
        $this->assertSame($this->yard->id, $unit->location_id);
        $trip->refresh();
        $this->assertSame('verified', $trip->out_check);
        $this->assertSame($admin->getKey(), $trip->out_checked_by);
        $this->assertSame('Crane job', $trip->out_check_remarks);
        $this->assertSame('waiting', $trip->in_check);

        $log = LifecycleLog::query()->where('action_id', 'vtout')->sole();
        $this->assertSame('dep', $log->status_id);
        $this->assertSame('2026-12-05 08:00:00', $log->logged_at->format('Y-m-d H:i:s'), 'dated when it left, not when it was checked');

        // It did go to that site, so a wrong "In" after it puts the unit back there.
        app(TripInService::class)->reject($unit, 'Only passed the gate', $admin);

        $this->assertSame('dep', $this->statusOf($unit));
        $this->assertSame($site->id, $unit->location_id);
        $this->assertSame('NAIA TERMINAL', $unit->currentLesseeName());
        $this->assertSame('rejected', $trip->refresh()->in_check);
    }

    public function test_checking_an_older_reading_does_not_undo_a_deployment_made_after_it(): void
    {
        [$unit, $first] = $this->wentOutAndCameBack();
        $admin = $this->assetAdmin();
        app(TripInService::class)->verify($unit, 'Back', $admin);
        $site = Location::create(['name' => 'Subic Site']);
        $unit->update(['lifecycle_status_id' => 'dep', 'location_id' => $site->id]);
        $this->confirmed($unit, 'dep', 'dep', '2026-12-10 08:00:00', $site->id);

        app(TripOutService::class)->verify($unit, ['purpose' => 'yard_transfer', 'location_id' => $this->otherYard->id, 'remarks' => 'Parking'], $admin, $first);

        $this->assertSame('dep', $this->statusOf($unit));
        $this->assertSame($site->id, $unit->location_id);
    }

    public function test_rejecting_an_older_reading_only_marks_it(): void
    {
        [$unit, $trip] = $this->wentOutAndCameBack();

        app(TripOutService::class)->reject($unit, 'Only passed the gate', $this->assetAdmin(), $trip);

        $this->assertSame('tin', $this->statusOf($unit));
        $this->assertSame('rejected', $trip->refresh()->out_check);
        $this->assertSame('Only passed the gate', $trip->out_check_remarks);
        $this->assertSame(0, LifecycleLog::query()->where('action_id', 'rtout')->count());
    }

    public function test_a_reading_is_checked_only_once(): void
    {
        [$unit, $trip] = $this->wentOutAndCameBack();
        $admin = $this->assetAdmin();
        app(TripOutService::class)->reject($unit, 'Wrong', $admin, $trip);

        $this->expectException(DomainException::class);
        app(TripOutService::class)->reject($unit, 'Again', $admin, $trip);
    }

    public function test_rejecting_the_newest_reading_returns_to_what_a_person_last_confirmed(): void
    {
        // The older "Out" is still waiting, so it does not count: the unit was Available before both.
        [$unit, $trip] = $this->wentOutAndCameBack();

        app(TripInService::class)->reject($unit, 'Wrong scan', $this->assetAdmin());

        $this->assertSame('idle', $this->statusOf($unit));
        $this->assertSame('waiting', $trip->refresh()->out_check);
    }

    public function test_rejecting_returns_to_the_status_before_the_reading_even_without_history(): void
    {
        foreach (['idle', 'udmt'] as $status) {
            $unit = $this->unit($status);
            $this->timeInTrip($unit, '2026-12-05 17:00:00');

            app(TripInService::class)->reject($unit, 'Wrong scan', $this->assetAdmin());

            $this->assertSame($status, $this->statusOf($unit));
        }
    }

    public function test_a_checked_reading_is_not_brought_up_again_when_its_time_is_corrected(): void
    {
        $unit = $this->unit('idle');
        $trip = $this->out($unit, '2026-12-05 08:00:00');
        app(TripOutService::class)->reject($unit, 'Did not leave', $this->assetAdmin());

        $trip->refresh()->update(['time_out' => '2026-12-05 08:05:00']);

        $this->assertSame('idle', $this->statusOf($unit));
        $this->assertSame('rejected', $trip->refresh()->out_check);
    }

    // ---- screens --------------------------------------------------------------------------------------

    /**
     * @param  list<string>  $permissions
     */
    private function actingAsChecker(array $permissions = ['VerifyTripOut:EquipmentResource', 'RejectTripOut:EquipmentResource']): void
    {
        $this->actingAsPageUser(['ViewAny:AssetMovementResource', 'View:AssetMovementResource', ...$permissions]);
    }

    private function row(AssetMovement $trip, string $direction): EquipmentMovement
    {
        return EquipmentMovement::query()->where('asset_movement_id', $trip->id)->where('direction', $direction)->sole();
    }

    public function test_every_waiting_row_has_its_buttons_and_checking_an_older_one_keeps_the_status(): void
    {
        [$unit, $trip] = $this->wentOutAndCameBack();
        $navotas = Location::create(['name' => 'Navotas Yard']);
        $this->actingAsChecker();
        $out = $this->row($trip, 'out');
        $in = $this->row($trip, 'in');

        Livewire::test(ListEquipmentMovements::class)
            ->assertActionVisible(TestAction::make('verifyTripOut')->table($out))
            ->assertActionVisible(TestAction::make('verifyTripIn')->table($in))
            ->assertActionHidden(TestAction::make('verifyTripIn')->table($out))
            ->assertSee('Waiting')
            ->callAction(TestAction::make('verifyTripOut')->table($out), ['purpose' => 'yard_transfer', 'transfer_to_id' => $navotas->id, 'remarks' => 'Parking'])
            ->assertHasNoActionErrors()
            ->assertSee('Verified')
            ->assertActionHidden(TestAction::make('verifyTripOut')->table($this->row($trip, 'out')));

        $this->assertSame('tin', $this->statusOf($unit));
        $this->assertSame('verified', $trip->refresh()->out_check);

        Livewire::test(ViewEquipmentMovement::class, ['record' => $out->id])
            ->assertSee(['Verified', 'Parking'])
            ->assertActionHidden('verifyTripOut');
    }

    public function test_the_buttons_on_an_older_row_still_need_the_permission(): void
    {
        [, $trip] = $this->wentOutAndCameBack();
        $this->actingAsChecker([]);

        Livewire::test(ListEquipmentMovements::class)
            ->assertActionHidden(TestAction::make('verifyTripOut')->table($this->row($trip, 'out')))
            ->assertActionHidden(TestAction::make('rejectTripOut')->table($this->row($trip, 'out')));
    }

    public function test_for_verification_lists_everything_waiting_oldest_first(): void
    {
        [, $trip] = $this->wentOutAndCameBack();
        $other = $this->unit('idle');
        $older = $this->out($other, '2026-12-02 08:00:00');
        $this->actingAsChecker();

        $expected = [$this->row($older, 'out'), $this->row($trip, 'out'), $this->row($trip, 'in')];

        Livewire::test(ListEquipmentMovements::class)
            ->set('activeTab', 'for_verification')
            ->assertCountTableRecords(3)
            ->assertCanSeeTableRecords($expected, inOrder: true);
    }

    public function test_the_unit_history_lists_a_check_above_the_reading_it_is_about(): void
    {
        [$unit, $trip] = $this->wentOutAndCameBack();
        app(TripOutService::class)->reject($unit, 'Only passed the gate', $this->assetAdmin(), $trip);
        app(TripInService::class)->verify($unit, 'Back', $this->assetAdmin());
        $this->actingAsPageUser();

        $expected = LifecycleLog::query()->whereIn('action_id', ['vtin', 'tin', 'tout', 'sidle'])->orderByDesc('logged_at')->orderByDesc('id')->get();
        $this->assertSame(['vtin', 'tin', 'tout', 'sidle'], $expected->pluck('action_id')->all());

        Livewire::test(LifecycleLogsRelationManager::class, ['ownerRecord' => $unit, 'pageClass' => ViewEquipment::class])
            ->assertCanSeeTableRecords($expected, inOrder: true);
    }

    // ---- existing data --------------------------------------------------------------------------------

    public function test_the_migration_marks_what_is_waiting_now_and_what_was_already_checked(): void
    {
        [$out, $checked, $skipped] = [$this->unit('tout'), $this->unit('idle'), $this->unit('dep')];

        [$waitingTrip, $checkedTrip, $skippedTrip] = AssetMovement::withoutEvents(fn (): array => [
            $this->out($out, '2026-12-05 08:00:00'),
            $this->out($checked, '2026-12-05 08:00:00'),
            $this->timeInTrip($skipped, '2026-12-04 17:00:00'),
        ]);
        $this->confirmed($checked, 'tout', 'tout', '2026-12-05 08:00:00');
        $this->confirmed($checked, 'rtout', 'idle', '2026-12-05 09:00:00');

        (require base_path(self::MIGRATION))->backfill();

        $this->assertSame('waiting', $waitingTrip->refresh()->out_check);
        $this->assertSame('rejected', $checkedTrip->refresh()->out_check);
        $this->assertNull($skippedTrip->refresh()->in_check);
        $this->assertSame(1, DB::table('asset_movements')->where('out_check', 'waiting')->count());
    }

    public function test_the_migration_does_not_move_a_check_of_a_disregarded_reading_onto_an_earlier_one(): void
    {
        $unit = $this->unit('idle');

        $earlier = AssetMovement::withoutEvents(function () use ($unit): AssetMovement {
            $earlier = $this->timeInTrip($unit, '2026-12-04 17:00:00');
            $this->timeInTrip($unit, '2026-12-05 17:00:00')->update(['disregarded_at' => now()]);

            return $earlier;
        });
        // The log of a time in is made when it is saved, after the time in itself.
        $this->confirmed($unit, 'tin', 'tin', '2026-12-05 17:01:00');
        $this->confirmed($unit, 'vtin', 'idle', '2026-12-05 18:00:00');

        (require base_path(self::MIGRATION))->backfill();

        $this->assertNull($earlier->refresh()->in_check);
    }

    public function test_the_catch_up_command_fixes_a_status_that_does_not_match_the_newest_reading(): void
    {
        $missed = $this->unit('idle');
        $decidedSince = $this->unit('idle');
        $retired = $this->unit('ret');

        $trips = AssetMovement::withoutEvents(fn (): array => [
            $this->timeInTrip($missed, '2026-12-05 17:00:00'),
            $this->timeInTrip($decidedSince, '2026-12-05 17:00:00'),
            $this->timeInTrip($retired, '2026-12-05 17:00:00'),
        ]);
        $this->confirmed($decidedSince, 'sidle', 'idle', '2026-12-06 08:00:00');

        $this->artisan('assets:trip-status-catch-up')
            ->expectsOutputToContain('0 unit(s) would go to Trip Out and 1 to Trip In')
            ->assertSuccessful();
        $this->assertSame('idle', $this->statusOf($missed));

        $this->artisan('assets:trip-status-catch-up', ['--execute' => true, '--force' => true])->assertSuccessful();

        $this->assertSame('tin', $this->statusOf($missed));
        $this->assertSame('waiting', $trips[0]->refresh()->in_check);
        $this->assertSame('idle', $this->statusOf($decidedSince));
        $this->assertSame('ret', $this->statusOf($retired));
    }
}
