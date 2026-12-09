<?php

namespace Tests\Feature;

use App\Models\AssetMovement;
use App\Models\Equipment;
use App\Models\LifecycleLog;
use App\Models\Location;
use App\Services\Rfid\MovementRecorder;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A deployed unit that times in at Valenzuela becomes Available by itself; nothing else changes.
 */
class TimeInAvailableTest extends AssetMovementTestCase
{
    private Location $otherYard;

    protected function setUp(): void
    {
        parent::setUp();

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

        Schema::create('actions', function (Blueprint $table): void {
            $table->string('a_id')->primary();
            $table->string('a_present_tense')->nullable();
            $table->string('a_past_tense')->nullable();
            $table->string('a_icon')->nullable();
        });

        Schema::create('asset_edit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->json('changes');
            $table->unsignedBigInteger('performed_by')->nullable();
            $table->timestamp('logged_at');
        });

        DB::table('actions')->insert(['a_id' => 'sidle', 'a_present_tense' => 'Available', 'a_past_tense' => 'Made available', 'a_icon' => 'heroicon-o-check']);

        $this->otherYard = Location::create(['name' => 'Navotas']);
        config(['asset_movements.available_yard_ids' => [$this->yard->id]]);
    }

    private function unit(string $status): Equipment
    {
        return Equipment::factory()->equipment()->create(['lifecycle_status_id' => $status, 'location_id' => $this->otherYard->id]);
    }

    private function deployedAt(Equipment $unit, string $when): void
    {
        LifecycleLog::query()->create([
            'asset_id' => $unit->eqm_id,
            'action_id' => 'dep',
            'status_id' => 'dep',
            'deploy_to_loc_id' => $this->otherYard->id,
            'logged_at' => Carbon::parse($when),
        ]);
    }

    private function timeInTrip(Equipment $unit, string $timeIn, ?int $yardId = null): AssetMovement
    {
        return AssetMovement::query()->create([
            'asset_id' => $unit->eqm_id,
            'time_out' => Carbon::parse($timeIn)->subDay(),
            'time_in' => Carbon::parse($timeIn),
            'yard_in_id' => $yardId ?? $this->yard->id,
        ]);
    }

    public function test_a_deployed_unit_that_times_in_at_the_yard_becomes_available_there(): void
    {
        $unit = $this->unit('dep');
        $this->deployedAt($unit, '2026-12-01 08:00:00');

        $this->timeInTrip($unit, '2026-12-05 17:00:00');

        $unit->refresh();
        $this->assertSame('idle', $unit->lifecycle_status_id);
        $this->assertSame($this->yard->id, $unit->location_id);

        $log = LifecycleLog::query()->where('action_id', 'sidle')->sole();
        $this->assertSame('idle', $log->status_id);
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

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
    }

    public function test_a_time_in_typed_onto_an_open_trip_does_the_same(): void
    {
        $unit = $this->unit('dep');
        $this->deployedAt($unit, '2026-12-01 08:00:00');
        $trip = AssetMovement::query()->create(['asset_id' => $unit->eqm_id, 'time_out' => '2026-12-02 08:00:00', 'yard_out_id' => $this->otherYard->id]);

        $this->assertSame('dep', $unit->refresh()->lifecycle_status_id);

        $trip->update(['time_in' => '2026-12-05 17:00:00', 'yard_in_id' => $this->yard->id]);

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
    }

    public function test_a_time_in_at_another_yard_changes_nothing_when_limited_to_the_listed_yards(): void
    {
        $unit = $this->unit('dep');
        $this->deployedAt($unit, '2026-12-01 08:00:00');

        $this->timeInTrip($unit, '2026-12-05 17:00:00', $this->otherYard->id);

        $this->assertSame('dep', $unit->refresh()->lifecycle_status_id);
        $this->assertSame(0, LifecycleLog::query()->where('action_id', 'sidle')->count());
    }

    public function test_a_hand_typed_time_in_at_any_yard_makes_the_unit_available_there_by_default(): void
    {
        config(['asset_movements.available_yard_ids' => []]);
        $unit = $this->unit('dep');
        $this->deployedAt($unit, '2026-12-01 08:00:00');

        $this->timeInTrip($unit, '2026-12-05 17:00:00', $this->otherYard->id);

        $unit->refresh();
        $this->assertSame('idle', $unit->lifecycle_status_id);
        $this->assertSame($this->otherYard->id, $unit->location_id);
        $this->assertSame('Navotas', LifecycleLog::query()->where('action_id', 'sidle')->sole()->deploy_to_loc_name);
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
        $this->assertSame('idle', $unit->lifecycle_status_id);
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

    public function test_service_vehicles_are_not_changed(): void
    {
        $vehicle = Equipment::factory()->serviceVehicle()->create(['lifecycle_status_id' => 'dep', 'location_id' => $this->otherYard->id]);

        $this->timeInTrip($vehicle, '2026-12-05 17:00:00');

        $this->assertSame('dep', $vehicle->refresh()->lifecycle_status_id);
        $this->assertSame($this->otherYard->id, $vehicle->location_id);
        $this->assertSame(0, LifecycleLog::query()->count());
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

        $this->assertSame('idle', $unit->refresh()->lifecycle_status_id);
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

        $this->assertSame(1, LifecycleLog::query()->where('action_id', 'sidle')->count());
    }
}
