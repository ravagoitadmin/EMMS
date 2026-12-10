<?php

namespace Tests\Feature;

use App\Filament\Resources\AssetMovements\AssetMovementResource;
use App\Filament\Resources\EquipmentMovements\EquipmentMovementResource;
use App\Filament\Resources\EquipmentMovements\Pages\ListEquipmentMovements;
use App\Filament\Resources\EquipmentMovements\Pages\ViewEquipmentMovement;
use App\Models\AssetMovement;
use App\Models\EquipmentMovement;
use App\Models\Location;
use App\Services\Rfid\MovementRecorder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Equipment Movements: one row for every time out and every time in of a unit (not one per RFID tag).
 */
class EquipmentMovementTest extends AssetMovementTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        (require base_path('database/migrations/2026_12_10_090000_create_equipment_movements_view.php'))->up();
    }

    public function test_a_trip_is_one_out_row_and_one_in_row(): void
    {
        $unit = $this->makeEquipment();
        $navotas = Location::create(['name' => 'Navotas']);
        $trip = AssetMovement::query()->create([
            'asset_id' => $unit->eqm_id,
            'time_out' => '2026-12-01 08:00:00',
            'yard_out_id' => $this->yard->id,
            'time_in' => '2026-12-03 17:00:00',
            'yard_in_id' => $navotas->id,
            'manual_in_by' => $this->makeUser()->user_id,
        ]);

        $rows = EquipmentMovement::query()->orderBy('moved_at')->get();

        $this->assertSame(['out', 'in'], $rows->pluck('direction')->all());
        $this->assertSame([$trip->id, $trip->id], $rows->pluck('asset_movement_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame([$this->yard->id, $navotas->id], $rows->pluck('yard_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame([false, true], $rows->pluck('is_manual')->all());
        $this->assertSame('2026-12-03 17:00:00', $rows[1]->moved_at->format('Y-m-d H:i:s'));
        $this->assertSame([$trip->id * 2, $trip->id * 2 + 1], $rows->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    public function test_a_unit_still_out_has_only_its_out_row_and_disregarded_trips_are_left_out(): void
    {
        $unit = $this->makeEquipment();
        AssetMovement::query()->create(['asset_id' => $unit->eqm_id, 'time_out' => '2026-12-05 08:00:00', 'yard_out_id' => $this->yard->id]);
        AssetMovement::query()->create(['asset_id' => $unit->eqm_id, 'time_out' => '2026-12-01 08:00:00', 'time_in' => '2026-12-02 08:00:00', 'disregarded_at' => now()]);

        $this->assertSame(['out'], EquipmentMovement::query()->pluck('direction')->all());
    }

    public function test_several_tags_of_one_unit_make_one_row_per_direction(): void
    {
        $unit = $this->makeEquipment();
        $front = $this->makeTag($unit, 'AAA1');
        $back = $this->makeTag($unit, 'AAA2');

        app(MovementRecorder::class)->record([
            $this->scan($front, 'OUT', '2026-12-01 08:00:00'),
            $this->scan($back, 'OUT', '2026-12-01 08:00:04'),
            $this->scan($front, 'IN', '2026-12-01 17:00:00'),
            $this->scan($back, 'IN', '2026-12-01 17:00:03'),
        ]);

        $this->assertSame(2, EquipmentMovement::query()->count());
        $this->assertEqualsCanonicalizing(['out', 'in'], EquipmentMovement::query()->pluck('direction')->all());
    }

    public function test_the_list_shows_the_movements_to_people_who_may_see_the_trips(): void
    {
        $unit = $this->makeEquipment();
        AssetMovement::query()->create(['asset_id' => $unit->eqm_id, 'time_out' => '2026-12-01 08:00:00', 'time_in' => '2026-12-01 17:00:00', 'yard_out_id' => $this->yard->id, 'yard_in_id' => $this->yard->id]);
        $viewer = $this->makeUser('Vic', 'Viewer');
        Filament::setCurrentPanel('admin');

        $this->actingAs($viewer);
        $this->assertFalse(EquipmentMovementResource::canViewAny());

        $viewer->givePermissionTo(Permission::findOrCreate('ViewAny:AssetMovementResource', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($viewer->refresh());

        $this->assertTrue(EquipmentMovementResource::canViewAny());
        Livewire::test(ListEquipmentMovements::class)
            ->assertCanSeeTableRecords(EquipmentMovement::query()->get())
            ->filterTable('direction', 'in')
            ->assertCountTableRecords(1);
    }

    public function test_clicking_a_movement_opens_its_own_details_with_a_link_to_the_trip(): void
    {
        $unit = $this->makeEquipment();
        $typist = $this->makeUser('Tess', 'Typist');
        $trip = AssetMovement::query()->create([
            'asset_id' => $unit->eqm_id,
            'time_out' => '2026-12-01 08:00:00',
            'yard_out_id' => $this->yard->id,
            'time_in' => '2026-12-03 17:00:00',
            'yard_in_id' => $this->yard->id,
            'manual_in_by' => $typist->user_id,
            'manual_in_remarks' => 'Scanner was down',
        ]);
        $in = EquipmentMovement::query()->where('direction', 'in')->sole();

        $viewer = $this->makeUser('Vic', 'Viewer');
        foreach (['ViewAny', 'View'] as $ability) {
            $viewer->givePermissionTo(Permission::findOrCreate("{$ability}:AssetMovementResource", 'web'));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel('admin');
        $this->actingAs($viewer->refresh());

        $this->assertSame(EquipmentMovementResource::getUrl('view', ['record' => $in]), EquipmentMovementResource::getUrl('view', ['record' => $in->id]));
        Livewire::test(ListEquipmentMovements::class)
            ->assertSee(EquipmentMovementResource::getUrl('view', ['record' => $in]), escape: false);

        Livewire::test(ViewEquipmentMovement::class, ['record' => $in->id])
            ->assertOk()
            ->assertSee(['In', 'Valenzuela Yard', 'Entered manually', 'Tess Typist', 'Scanner was down', 'Pending acknowledgement'])
            ->assertActionVisible('viewTrip')
            ->assertActionHasUrl('viewTrip', AssetMovementResource::getUrl('view', ['record' => $trip->id]));
    }
}
