<?php

namespace App\Console\Commands;

use App\Services\Google\EquipmentSheetSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Updates the values of the "equipments" tab of the AppSheet spreadsheet from EMS (see EquipmentSheetSync).
 * Preview by default; the scheduler runs it with --execute when EQUIPMENT_SHEET_SYNC_ENABLED is on.
 */
class SyncEquipmentSheet extends Command
{
    protected $signature = 'equipments:sync-sheet
        {--execute : Really update the sheet; without it the command only shows what would change}
        {--max-cells=10000 : Stop without writing when more cells than this would change (a safety limit)}
        {--max-remove=1000 : Stop without writing when more rows than this would be removed (a safety limit)}
        {--if-changed : With --execute: do nothing while EMS is unchanged since the last full sync (the scheduler uses this); a full sync still runs every services.google.equipment_sheet.repair_minutes}';

    protected $description = 'Make the "equipments" sheet match the equipment in EMS: update its rows, add the units it does not have yet and remove the rows EMS does not have';

    /** Cache key of [hash of the EMS data, time of the last full sync] saved after a successful sync. */
    public const STATE_CACHE_KEY = 'equipments.sheet_sync_state';

    public function handle(EquipmentSheetSync $sync): int
    {
        // Taken before the sheet is read: a unit that changes during the run makes the next run see a new hash.
        $fingerprint = $this->option('execute') && $this->option('if-changed') ? $sync->fingerprint() : null;

        if ($fingerprint !== null && $this->unchangedSinceLastFullSync($fingerprint)) {
            $this->line('EMS has not changed since the last full sync. Nothing to do.');

            return self::SUCCESS;
        }

        try {
            $plan = $sync->plan();
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Could not read the sheet: '.$exception->getMessage());

            return self::FAILURE;
        }

        $counts = $plan['counts'];

        $this->table(['Result', 'Count'], [
            ['Rows in the sheet (with an eqm_id)', $counts['sheet_rows']],
            ['  found in EMS', $counts['matched']],
            ['  already up to date', $counts['unchanged']],
            ['  to update', $counts['rows_to_update']],
            ['Cells to update', $counts['cells_to_update']],
            ['Sheet rows whose eqm_id is not in EMS (rows to remove)', $counts['rows_to_remove']],
            ['EMS equipment not in the sheet yet (rows to add)', $counts['rows_to_add']],
            ['eqm_id listed twice in the sheet (both updated)', $counts['duplicate_ids']],
        ]);

        if ($plan['unknown_types'] !== []) {
            $this->warn('The asset_types tab of the sheet does not list asset type id '.implode(', ', $plan['unknown_types']).', so asset_type_id was left as it is for those rows. Add the type to that tab first.');
        }

        if ($plan['rows_to_remove'] !== [] && ! $this->option('execute')) {
            $this->line('Rows to remove (sheet row numbers): '.implode(', ', array_slice($plan['rows_to_remove'], 0, 30)).(count($plan['rows_to_remove']) > 30 ? ', ...' : ''));
        }

        if ($plan['cells'] !== [] && ! $this->option('execute')) {
            $this->table(['Row', 'eqm_id', 'Column', 'Sheet now', 'EMS'], array_map(
                fn (array $cell): array => [$cell['row'], $cell['id'], $cell['column'], $cell['from'] === '' ? '(empty)' : $cell['from'], $cell['to']],
                array_slice($plan['cells'], 0, 15),
            ));

            if (count($plan['cells']) > 15) {
                $this->line('... and '.(count($plan['cells']) - 15).' more.');
            }
        }

        if (! $this->option('execute')) {
            $this->info('Preview only - the sheet was not changed. Run again with --execute to update it.');

            return self::SUCCESS;
        }

        $cells = $counts['cells_to_update'] + $counts['cells_to_add'];

        if ($cells > (int) $this->option('max-cells')) {
            $this->error("{$cells} cells would change, more than --max-cells={$this->option('max-cells')}. Nothing was written. Check the preview, then raise --max-cells if it is right.");

            return self::FAILURE;
        }

        if ($counts['rows_to_remove'] > (int) $this->option('max-remove')) {
            $this->error("{$counts['rows_to_remove']} rows would be removed, more than --max-remove={$this->option('max-remove')}. Nothing was written. Check the preview, then raise --max-remove if it is right.");

            return self::FAILURE;
        }

        try {
            $written = $sync->apply($plan);
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Could not update the sheet: '.$exception->getMessage());

            return self::FAILURE;
        }

        $message = "Updated {$written['updated']} cell(s) in {$counts['rows_to_update']} row(s), added {$written['added']} row(s) and removed {$written['removed']} row(s) in the equipments sheet";

        if ($written['updated'] + $written['added'] + $written['removed'] > 0) {
            activity('Sync')
                ->event('updated')
                ->withProperties(['cells' => $written['updated'], 'rows' => $counts['rows_to_update'], 'rows_added' => $written['added'], 'rows_removed' => $written['removed']])
                ->log($message);
        }

        $this->info($message.'.');

        // Remembered only after a successful write: a failure or a safety stop is retried at the next run.
        if ($fingerprint !== null) {
            Cache::forever(self::STATE_CACHE_KEY, ['hash' => $fingerprint, 'at' => now()->getTimestamp()]);
        }

        return self::SUCCESS;
    }

    /**
     * Whether EMS is the same as at the last full sync, which was less than repair_minutes ago.
     */
    private function unchangedSinceLastFullSync(string $fingerprint): bool
    {
        $state = Cache::get(self::STATE_CACHE_KEY);
        $repairSeconds = (int) config('services.google.equipment_sheet.repair_minutes') * 60;

        return is_array($state)
            && ($state['hash'] ?? null) === $fingerprint
            && now()->getTimestamp() - (int) ($state['at'] ?? 0) < $repairSeconds;
    }
}
