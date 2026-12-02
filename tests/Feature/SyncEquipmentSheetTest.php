<?php

namespace Tests\Feature;

use App\Console\Commands\SyncEquipmentSheet;
use App\Models\Equipment;
use App\Services\Google\EquipmentSheetSync;
use App\Services\Google\GoogleSheetWriter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;

class SyncEquipmentSheetTest extends AssetMovementTestCase
{
    private const HEADER = ['eqm_id', 'asset_type_id', 'eqm_name', 'eqm_prc_code', 'lifecycle_status_id'];

    private MockInterface $sheet;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google.equipment_sheet.tab' => 'equipments']);
        $this->sheet = Mockery::mock(GoogleSheetWriter::class);
        $this->app->instance(GoogleSheetWriter::class, $this->sheet);
    }

    /**
     * @param  list<list<mixed>>  $rows
     */
    private function sheetHas(array $rows, array $header = self::HEADER, array $types = [1, 2, 3]): void
    {
        $this->sheet->shouldReceive('values')->with('equipments')->andReturn([$header, ...$rows]);
        $this->sheet->shouldReceive('values')->with('asset_types')->andReturn([['id', 'name'], ...array_map(fn (int $id): array => [(string) $id, 'Type '.$id], $types)]);
    }

    private function unit(array $attributes = []): Equipment
    {
        return Equipment::factory()->equipment()->create($attributes);
    }

    public function test_the_preview_shows_what_would_change_and_writes_nothing(): void
    {
        $unit = $this->unit(['eqm_name' => 'Crane 1', 'eqm_prc_code' => 'CR1', 'lifecycle_status_id' => 'dep']);
        $this->sheetHas([[(string) $unit->eqm_id, '1', 'Old name', 'CR1', 'idle']]);
        $this->sheet->shouldNotReceive('writeCells');

        $this->artisan('equipments:sync-sheet')
            ->expectsOutputToContain('Preview only')
            ->assertSuccessful();
    }

    public function test_only_the_values_that_differ_are_written_to_their_own_cells(): void
    {
        $unit = $this->unit(['eqm_name' => 'Crane 1', 'eqm_prc_code' => 'CR1', 'lifecycle_status_id' => 'dep']);
        $same = $this->unit(['eqm_name' => 'Crane 2', 'eqm_prc_code' => 'CR2', 'lifecycle_status_id' => 'ret']);
        $this->sheetHas([
            [(string) $unit->eqm_id, (string) $unit->asset_type_id, 'Old name', 'CR1', 'idle'],
            [(string) $same->eqm_id, (string) $same->asset_type_id, 'Crane 2', 'CR2', 'ret'],
        ]);

        $this->sheet->shouldReceive('writeCells')->once()->with('equipments', [
            ['cell' => 'C2', 'value' => 'Crane 1'],
            ['cell' => 'E2', 'value' => 'dep'],
        ]);

        $this->artisan('equipments:sync-sheet', ['--execute' => true])
            ->expectsOutputToContain('Updated 2 cell(s) in 1 row(s)')
            ->assertSuccessful();
    }

    public function test_a_retired_or_disposed_unit_is_written_as_its_lifecycle_status(): void
    {
        $retired = $this->unit(['eqm_name' => 'Old crane', 'eqm_prc_code' => 'OC1', 'lifecycle_status_id' => 'ret']);
        $disposed = $this->unit(['eqm_name' => 'Sold crane', 'eqm_prc_code' => 'SC1', 'lifecycle_status_id' => 'dsp']);
        $this->sheetHas([
            [(string) $retired->eqm_id, (string) $retired->asset_type_id, 'Old crane', 'OC1', 'idle'],
            [(string) $disposed->eqm_id, (string) $disposed->asset_type_id, 'Sold crane', 'SC1', 'dep'],
        ]);

        $this->sheet->shouldReceive('writeCells')->once()->with('equipments', [
            ['cell' => 'E2', 'value' => 'ret'],
            ['cell' => 'E3', 'value' => 'dsp'],
        ]);

        $this->artisan('equipments:sync-sheet', ['--execute' => true])->assertSuccessful();
    }

    public function test_the_sheet_mirrors_ems_missing_units_are_added_and_rows_ems_does_not_have_are_removed(): void
    {
        $known = $this->unit(['eqm_name' => 'Crane 3', 'eqm_prc_code' => 'CR3', 'lifecycle_status_id' => 'dep']);
        $missing = $this->unit(['eqm_name' => 'Not in the sheet', 'eqm_prc_code' => 'NIS', 'lifecycle_status_id' => 'ret']);
        $this->sheetHas([
            ['99999', '', 'RAVAGO RENTALS', '1010', ''],
            [(string) $known->eqm_id, (string) $known->asset_type_id, 'Crane 3', 'CR3', 'dep'],
            ['', '', 'A note without an eqm_id', '', ''],
            ['99998', '', 'SMART RIGS CRANE CORP', '1020', ''],
        ]);
        $this->sheet->shouldNotReceive('writeCells');
        $this->sheet->shouldReceive('appendRows')->once()->with('equipments', 6, [
            [$missing->eqm_id, (int) $missing->asset_type_id, 'Not in the sheet', 'NIS', 'ret'],
        ])->ordered();
        // Removed after the new rows are added, so the row numbers read at the start still point at the right rows.
        $this->sheet->shouldReceive('deleteRows')->once()->with('equipments', [2, 5])->ordered();

        $this->artisan('equipments:sync-sheet', ['--execute' => true])
            ->expectsOutputToContain('added 1 row(s) and removed 2 row(s)')
            ->assertSuccessful();
    }

    public function test_the_preview_lists_the_rows_to_remove_without_removing_them(): void
    {
        $known = $this->unit(['eqm_name' => 'Known', 'eqm_prc_code' => 'KN1', 'lifecycle_status_id' => 'dep']);
        $this->sheetHas([
            [(string) $known->eqm_id, (string) $known->asset_type_id, 'Known', 'KN1', 'dep'],
            ['99999', '', 'RAVAGO RENTALS', '1010', ''],
        ]);
        $this->sheet->shouldNotReceive('deleteRows');

        $this->artisan('equipments:sync-sheet')
            ->expectsOutputToContain('Rows to remove (sheet row numbers): 3')
            ->expectsOutputToContain('Preview only')
            ->assertSuccessful();
    }

    public function test_too_many_rows_to_remove_stop_without_writing(): void
    {
        $known = $this->unit(['eqm_name' => 'Known', 'eqm_prc_code' => 'KN2', 'lifecycle_status_id' => 'dep']);
        $this->sheetHas([
            [(string) $known->eqm_id, (string) $known->asset_type_id, 'Known', 'KN2', 'dep'],
            ['99997', '', 'A', '1', ''],
            ['99998', '', 'B', '2', ''],
        ]);
        $this->sheet->shouldNotReceive('deleteRows');
        $this->sheet->shouldNotReceive('writeCells');

        $this->artisan('equipments:sync-sheet', ['--execute' => true, '--max-remove' => 1])
            ->expectsOutputToContain('2 rows would be removed, more than --max-remove=1. Nothing was written.')
            ->assertFailed();
    }

    public function test_rows_are_deleted_bottom_first_with_neighbours_together_and_never_the_header(): void
    {
        $this->assertSame([[9, 10], [5, 5], [2, 3]], GoogleSheetWriter::deletionRanges([2, 3, 5, 9, 10, 1, 3]));
        $this->assertSame([], GoogleSheetWriter::deletionRanges([1]));
    }

    public function test_a_new_row_follows_the_column_order_of_the_sheet_and_leaves_an_unlisted_type_empty(): void
    {
        $missing = $this->unit(['eqm_name' => 'Crane 7', 'eqm_prc_code' => 'CR7', 'lifecycle_status_id' => 'dep']);
        $other = (int) $missing->asset_type_id === 1 ? 2 : 1;
        $known = $this->unit(['eqm_name' => 'Known', 'eqm_prc_code' => 'KN7', 'lifecycle_status_id' => 'dep']);
        $this->sheetHas([['Known', '', 'KN7', 'dep', (string) $known->eqm_id]], ['eqm_name', 'asset_type_id', 'eqm_prc_code', 'lifecycle_status_id', 'eqm_id'], types: [$other]);
        $this->sheet->shouldReceive('writeCells')->never();
        $this->sheet->shouldReceive('appendRows')->once()->with('equipments', 3, [
            ['Crane 7', '', 'CR7', 'dep', $missing->eqm_id],
        ]);

        $this->artisan('equipments:sync-sheet', ['--execute' => true])->assertSuccessful();
    }

    public function test_the_preview_adds_nothing_and_the_rows_count_toward_the_safety_limit(): void
    {
        $known = $this->unit(['eqm_name' => 'Known', 'eqm_prc_code' => 'KN8', 'lifecycle_status_id' => 'dep']);
        $this->unit(['eqm_name' => 'Crane 8', 'eqm_prc_code' => 'CR8']);
        $this->sheetHas([[(string) $known->eqm_id, (string) $known->asset_type_id, 'Known', 'KN8', 'dep']]);
        $this->sheet->shouldNotReceive('writeCells');
        $this->sheet->shouldNotReceive('appendRows');

        $this->artisan('equipments:sync-sheet')->expectsOutputToContain('Preview only')->assertSuccessful();

        $this->sheet->shouldNotReceive('appendRows');
        $this->artisan('equipments:sync-sheet', ['--execute' => true, '--max-cells' => 4])
            ->expectsOutputToContain('Nothing was written')
            ->assertFailed();
    }

    public function test_an_empty_value_in_ems_never_blanks_a_cell_in_the_sheet(): void
    {
        $unit = $this->unit(['eqm_name' => 'Crane 4', 'eqm_prc_code' => null, 'lifecycle_status_id' => null]);
        $this->sheetHas([[(string) $unit->eqm_id, (string) $unit->asset_type_id, 'Crane 4', 'KEEP-ME', 'dep']]);
        $this->sheet->shouldNotReceive('writeCells');

        $this->artisan('equipments:sync-sheet', ['--execute' => true])->assertSuccessful();
    }

    public function test_a_sheet_with_the_columns_in_another_order_is_written_to_the_right_cells(): void
    {
        $unit = $this->unit(['eqm_name' => 'Crane 5', 'eqm_prc_code' => 'CR5', 'lifecycle_status_id' => 'dep']);
        $this->sheetHas(
            [['stale', (string) $unit->asset_type_id, 'OLD', 'dep', (string) $unit->eqm_id]],
            ['eqm_name', 'asset_type_id', 'eqm_prc_code', 'lifecycle_status_id', 'eqm_id'],
        );

        $this->sheet->shouldReceive('writeCells')->once()->with('equipments', [
            ['cell' => 'A2', 'value' => 'Crane 5'],
            ['cell' => 'C2', 'value' => 'CR5'],
        ]);

        $this->artisan('equipments:sync-sheet', ['--execute' => true])->assertSuccessful();
    }

    public function test_a_missing_column_or_a_sheet_with_no_matching_ids_stops_without_writing(): void
    {
        $this->unit();
        $this->sheet->shouldNotReceive('writeCells');

        $this->sheetHas([['1', 'x']], ['eqm_id', 'eqm_name']);
        $this->artisan('equipments:sync-sheet', ['--execute' => true])
            ->expectsOutputToContain('has no column named asset_type_id, eqm_prc_code, lifecycle_status_id')
            ->assertFailed();
    }

    public function test_a_sheet_without_the_old_active_column_is_fine(): void
    {
        $unit = $this->unit(['eqm_name' => 'Crane 9', 'eqm_prc_code' => 'CR9', 'lifecycle_status_id' => 'idle']);
        $this->sheetHas([[(string) $unit->eqm_id, (string) $unit->asset_type_id, 'Crane 9', 'CR9', 'idle']]);
        $this->sheet->shouldNotReceive('writeCells');
        $this->sheet->shouldNotReceive('appendRows');

        $this->artisan('equipments:sync-sheet', ['--execute' => true])
            ->doesntExpectOutputToContain('eqm_is_active')
            ->assertSuccessful();
    }

    public function test_none_of_the_ids_matching_stops_without_writing(): void
    {
        $this->unit();
        $this->sheet->shouldNotReceive('writeCells');
        $this->sheetHas([['88888', '1', 'Other', 'X', 'dep']]);

        $this->artisan('equipments:sync-sheet', ['--execute' => true])
            ->expectsOutputToContain('None of the eqm_id values in the sheet exist in EMS')
            ->assertFailed();
    }

    public function test_too_many_changes_stop_without_writing(): void
    {
        $unit = $this->unit(['eqm_name' => 'Crane 6', 'eqm_prc_code' => 'CR6', 'lifecycle_status_id' => 'dep']);
        $this->sheetHas([[(string) $unit->eqm_id, '', 'OLD', 'OLD', 'idle']]);
        $this->sheet->shouldNotReceive('writeCells');

        $this->artisan('equipments:sync-sheet', ['--execute' => true, '--max-cells' => 2])
            ->expectsOutputToContain('Nothing was written')
            ->assertFailed();
    }

    public function test_an_asset_type_is_only_written_when_the_asset_types_tab_lists_it(): void
    {
        $unit = $this->unit(['eqm_name' => 'Van 1', 'eqm_prc_code' => 'VAN1', 'lifecycle_status_id' => 'dep']);
        $typeId = (int) $unit->asset_type_id;
        $other = $typeId === 1 ? 2 : 1;
        $this->sheetHas([[(string) $unit->eqm_id, (string) $other, 'Van 1', 'VAN1', 'dep']], types: [$other]);
        $this->sheet->shouldNotReceive('writeCells');

        $this->artisan('equipments:sync-sheet', ['--execute' => true])
            ->expectsOutputToContain("does not list asset type id {$typeId}")
            ->assertSuccessful();
    }

    public function test_a_listed_asset_type_is_written(): void
    {
        $unit = $this->unit(['eqm_name' => 'Van 2', 'eqm_prc_code' => 'VAN2', 'lifecycle_status_id' => 'dep']);
        $this->sheetHas([[(string) $unit->eqm_id, '', 'Van 2', 'VAN2', 'dep']], types: [(int) $unit->asset_type_id]);
        $this->sheet->shouldReceive('writeCells')->once()->with('equipments', [['cell' => 'B2', 'value' => (int) $unit->asset_type_id]]);

        $this->artisan('equipments:sync-sheet', ['--execute' => true])->assertSuccessful();
    }

    /** Runs the scheduled form of the command (what the scheduler runs every minute). */
    private function scheduledRun(): void
    {
        $this->artisan('equipments:sync-sheet', ['--execute' => true, '--if-changed' => true])->assertSuccessful();
    }

    public function test_the_scheduled_run_does_nothing_while_ems_is_unchanged_and_never_asks_google(): void
    {
        Cache::forget(SyncEquipmentSheet::STATE_CACHE_KEY);
        Carbon::setTestNow('2026-12-02 08:00:00');
        $unit = $this->unit(['eqm_name' => 'Crane 1', 'eqm_prc_code' => 'CR1', 'lifecycle_status_id' => 'dep']);
        $this->sheetHas([[(string) $unit->eqm_id, (string) $unit->asset_type_id, 'Crane 1', 'CR1', 'dep']]);

        // The first run compares the sheet (two reads: the equipments tab and the asset_types tab) and remembers EMS.
        $this->scheduledRun();

        // The next ones read nothing.
        $this->sheet->shouldNotReceive('values');
        Carbon::setTestNow('2026-12-02 08:01:00');
        $this->scheduledRun();
        Carbon::setTestNow('2026-12-02 08:30:00');
        $this->scheduledRun();
    }

    public function test_the_scheduled_run_syncs_again_when_a_unit_changes(): void
    {
        Cache::forget(SyncEquipmentSheet::STATE_CACHE_KEY);
        Carbon::setTestNow('2026-12-02 08:00:00');
        $unit = $this->unit(['eqm_name' => 'Crane 1', 'eqm_prc_code' => 'CR1', 'lifecycle_status_id' => 'dep']);
        $this->sheet->shouldReceive('values')->with('equipments')->twice()->andReturn(
            [self::HEADER, [(string) $unit->eqm_id, (string) $unit->asset_type_id, 'Crane 1', 'CR1', 'dep']],
            [self::HEADER, [(string) $unit->eqm_id, (string) $unit->asset_type_id, 'Crane 1', 'CR1', 'dep']],
        );
        $this->sheet->shouldReceive('values')->with('asset_types')->andReturn([['id', 'name'], ['1', 'Equipment'], ['2', 'Accessory'], ['3', 'Service Vehicle']]);
        $this->sheet->shouldReceive('writeCells')->once()->with('equipments', [['cell' => 'E2', 'value' => 'ret']]);

        $this->scheduledRun();

        DB::table('equipment_units')->where('eqm_id', $unit->eqm_id)->update(['lifecycle_status_id' => 'ret']);
        Carbon::setTestNow('2026-12-02 08:01:00');
        $this->scheduledRun();
    }

    public function test_a_full_comparison_still_runs_after_the_repair_time_so_edits_made_in_the_sheet_are_put_right(): void
    {
        Cache::forget(SyncEquipmentSheet::STATE_CACHE_KEY);
        config(['services.google.equipment_sheet.repair_minutes' => 60]);
        Carbon::setTestNow('2026-12-02 08:00:00');
        $unit = $this->unit(['eqm_name' => 'Crane 1', 'eqm_prc_code' => 'CR1', 'lifecycle_status_id' => 'dep']);
        $this->sheet->shouldReceive('values')->with('equipments')->twice()->andReturn(
            [self::HEADER, [(string) $unit->eqm_id, (string) $unit->asset_type_id, 'Crane 1', 'CR1', 'dep']],
            // Someone typed over the status in the sheet.
            [self::HEADER, [(string) $unit->eqm_id, (string) $unit->asset_type_id, 'Crane 1', 'CR1', 'idle']],
        );
        $this->sheet->shouldReceive('values')->with('asset_types')->andReturn([['id', 'name'], ['1', 'Equipment'], ['2', 'Accessory'], ['3', 'Service Vehicle']]);
        $this->sheet->shouldReceive('writeCells')->once()->with('equipments', [['cell' => 'E2', 'value' => 'dep']]);

        $this->scheduledRun();

        Carbon::setTestNow('2026-12-02 08:59:00');
        $this->scheduledRun(); // 59 minutes later: still skipped

        Carbon::setTestNow('2026-12-02 09:00:00');
        $this->scheduledRun(); // 60 minutes later: compared in full, and the edit is corrected
    }

    public function test_clearing_the_cache_just_means_one_more_full_comparison(): void
    {
        Carbon::setTestNow('2026-12-02 08:00:00');
        $unit = $this->unit(['eqm_name' => 'Crane 1', 'eqm_prc_code' => 'CR1', 'lifecycle_status_id' => 'dep']);
        $this->sheet->shouldReceive('values')->with('equipments')->twice()->andReturn([self::HEADER, [(string) $unit->eqm_id, (string) $unit->asset_type_id, 'Crane 1', 'CR1', 'dep']]);
        $this->sheet->shouldReceive('values')->with('asset_types')->andReturn([['id', 'name'], ['1', 'Equipment'], ['2', 'Accessory'], ['3', 'Service Vehicle']]);

        Cache::forget(SyncEquipmentSheet::STATE_CACHE_KEY);
        $this->scheduledRun();
        Cache::flush();
        $this->scheduledRun();
    }

    public function test_a_stop_at_a_safety_limit_is_not_remembered_so_it_is_retried(): void
    {
        Cache::forget(SyncEquipmentSheet::STATE_CACHE_KEY);
        $unit = $this->unit(['eqm_name' => 'Crane 1', 'eqm_prc_code' => 'CR1', 'lifecycle_status_id' => 'dep']);
        $this->sheet->shouldReceive('values')->with('equipments')->twice()->andReturn([self::HEADER, [(string) $unit->eqm_id, '', 'OLD', 'OLD', 'idle']]);
        $this->sheet->shouldReceive('values')->with('asset_types')->andReturn([['id', 'name'], ['1', 'Equipment'], ['2', 'Accessory'], ['3', 'Service Vehicle']]);
        $this->sheet->shouldNotReceive('writeCells');

        foreach ([1, 2] as $attempt) {
            $this->artisan('equipments:sync-sheet', ['--execute' => true, '--if-changed' => true, '--max-cells' => 1])->assertFailed();
        }

        $this->assertNull(Cache::get(SyncEquipmentSheet::STATE_CACHE_KEY));
    }

    public function test_a_manual_run_always_compares_in_full_and_the_preview_never_uses_the_shortcut(): void
    {
        Cache::forget(SyncEquipmentSheet::STATE_CACHE_KEY);
        $unit = $this->unit(['eqm_name' => 'Crane 1', 'eqm_prc_code' => 'CR1', 'lifecycle_status_id' => 'dep']);
        $this->sheet->shouldReceive('values')->with('equipments')->times(3)->andReturn([self::HEADER, [(string) $unit->eqm_id, (string) $unit->asset_type_id, 'Crane 1', 'CR1', 'dep']]);
        $this->sheet->shouldReceive('values')->with('asset_types')->andReturn([['id', 'name'], ['1', 'Equipment'], ['2', 'Accessory'], ['3', 'Service Vehicle']]);

        $this->scheduledRun(); // remembers EMS
        $this->artisan('equipments:sync-sheet', ['--execute' => true])->assertSuccessful();
        $this->artisan('equipments:sync-sheet', ['--if-changed' => true])->expectsOutputToContain('Preview only')->assertSuccessful();
    }

    public function test_the_fingerprint_changes_when_a_unit_is_added_removed_or_edited_in_a_synced_column(): void
    {
        $sync = app(EquipmentSheetSync::class);
        $unit = $this->unit(['eqm_name' => 'Crane 1', 'eqm_prc_code' => 'CR1', 'lifecycle_status_id' => 'dep']);
        $first = $sync->fingerprint();

        $this->assertSame($first, $sync->fingerprint());

        DB::table('equipment_units')->where('eqm_id', $unit->eqm_id)->update(['lifecycle_status_id' => 'ret']);
        $second = $sync->fingerprint();
        $this->assertNotSame($first, $second);

        DB::table('equipment_units')->where('eqm_id', $unit->eqm_id)->update(['eqm_name' => 'Crane One']);
        $third = $sync->fingerprint();
        $this->assertNotSame($second, $third);

        $other = $this->unit(['eqm_name' => 'Crane 2', 'eqm_prc_code' => 'CR2', 'lifecycle_status_id' => 'dep']);
        $fourth = $sync->fingerprint();
        $this->assertNotSame($third, $fourth);

        DB::table('equipment_units')->where('eqm_id', $other->eqm_id)->delete();
        $this->assertSame($third, $sync->fingerprint());
    }

    public function test_the_schedule_runs_only_when_it_is_switched_on(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'equipments:sync-sheet'));

        $this->assertNotNull($event);
        $this->assertStringContainsString('--execute', $event->command);
        $this->assertStringContainsString('--if-changed', $event->command);
        $this->assertSame('*/'.config('services.google.equipment_sheet.every_minutes').' * * * *', $event->expression);

        config(['services.google.equipment_sheet.enabled' => false]);
        $this->assertFalse($event->filtersPass($this->app));

        config(['services.google.equipment_sheet.enabled' => true]);
        $this->assertTrue($event->filtersPass($this->app));
    }
}
