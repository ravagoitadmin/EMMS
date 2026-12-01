<?php

namespace App\Console\Commands;

use App\Services\Assets\AssetPurger;
use App\Services\Assets\DuplicateAssetFinder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Removes retired / disposed assets that are an old copy of an asset in service (see DuplicateAssetFinder). Anything
 * attached to the old copy (work orders, maintenance tasks, schedules, trips, tags, accessories, categories,
 * inspections) is first moved to the asset in service; then the old record and its automatic logs are deleted.
 * Preview by default; only the "certain" group is removed unless --include-check is given.
 */
class RemoveDuplicateAssets extends Command
{
    protected $signature = 'assets:remove-duplicates
        {--include-check : Also remove the "check" group (near-identical name or same plate/serial/chassis), after reviewing it}
        {--execute : Really remove; without it the command only shows what it would do}
        {--force : Skip the confirmation question (with --execute)}';

    protected $description = 'Remove retired assets that are an old copy of an asset in service, moving their work orders and other links to it first';

    public function handle(DuplicateAssetFinder $finder, AssetPurger $purger): int
    {
        $pairs = collect($finder->find());
        $groups = $this->option('include-check') ? [DuplicateAssetFinder::CERTAIN, DuplicateAssetFinder::CHECK] : [DuplicateAssetFinder::CERTAIN];
        $toRemove = $pairs->filter(fn (array $pair): bool => in_array($pair['group'], $groups, true))->values();

        $this->table(['Group', 'Pairs', 'Removed by this run'], collect([
            DuplicateAssetFinder::CERTAIN => 'Certain duplicates',
            DuplicateAssetFinder::CHECK => 'Check first (use --include-check to remove)',
            DuplicateAssetFinder::NOT => 'Different machines (never removed)',
        ])->map(fn (string $label, string $group): array => [
            $label,
            $pairs->where('group', $group)->count(),
            in_array($group, $groups, true) ? 'yes' : 'no',
        ])->values()->all());

        foreach ([DuplicateAssetFinder::CERTAIN, DuplicateAssetFinder::CHECK, DuplicateAssetFinder::NOT] as $group) {
            $rows = $pairs->where('group', $group);

            if ($rows->isEmpty()) {
                continue;
            }

            $this->line(match ($group) {
                DuplicateAssetFinder::CERTAIN => 'Certain duplicates (old record -> asset in service):',
                DuplicateAssetFinder::CHECK => 'Check first:',
                default => 'Not duplicates, left alone:',
            });
            $this->table(['Old code', 'Old name', 'Current code', 'Current name', 'Why', 'Attached to the old record'], $rows->map(fn (array $pair): array => [
                $pair['old']->eqm_prc_code,
                mb_strimwidth((string) $pair['old']->eqm_name, 0, 40, '…'),
                $pair['current']->eqm_prc_code,
                mb_strimwidth((string) $pair['current']->eqm_name, 0, 40, '…'),
                $pair['evidence'],
                $this->describeLinks($this->links((int) $pair['old']->eqm_id, (string) $pair['old']->eqm_prc_code)),
            ])->values()->all());
        }

        if ($toRemove->isEmpty()) {
            $this->info('Nothing to remove.');

            return self::SUCCESS;
        }

        if (! $this->option('execute')) {
            $this->info("Preview only. Nothing was changed. Run again with --execute to remove {$toRemove->count()} old record(s).");

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Remove {$toRemove->count()} old record(s), after moving what is attached to them to the asset in service? This cannot be undone.", false)) {
            $this->warn('Cancelled. Nothing was changed.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($toRemove, $purger): void {
            foreach ($toRemove as $pair) {
                $this->moveLinks((int) $pair['old']->eqm_id, (int) $pair['current']->eqm_id, (string) $pair['old']->eqm_prc_code, (string) $pair['current']->eqm_prc_code);
            }

            $purger->purge($toRemove->map(fn (array $pair): int => (int) $pair['old']->eqm_id)->all());
        });

        $report = $this->writeReport($toRemove->all());
        $message = "Removed {$toRemove->count()} duplicate asset record(s)";

        activity()
            ->event('deleted')
            ->withProperties([
                'removed' => $toRemove->map(fn (array $pair): string => "{$pair['old']->eqm_prc_code} -> {$pair['current']->eqm_prc_code}")->all(),
                'report' => $report,
            ])
            ->log($message.', their links moved to the asset in service');

        $this->info("{$message}. Report: {$report}");

        return self::SUCCESS;
    }

    /**
     * What is attached to the old record, by kind.
     *
     * @return array<string, int>
     */
    private function links(int $oldId, string $oldCode): array
    {
        $count = fn (string $table, string $column, mixed $value): int => Schema::hasTable($table) && Schema::hasColumn($table, $column)
            ? DB::table($table)->where($column, $value)->count()
            : 0;

        return array_filter([
            'work orders' => $count('work_orders', 'wo_eqm_id', $oldId),
            'maintenance tasks' => $count('maintenance_tasks', 'mt_eqm_id', $oldId),
            'schedules' => $count('equipment_tasks_schedules', 'ets_eqm_id', $oldId),
            'trips' => $count('asset_movements', 'asset_id', $oldId),
            'RFID tags' => $count('asset_tags', 'asset_parent_id', $oldId),
            'accessories' => $count('equipment_units', 'parent_id', $oldId),
            'categories' => $count('equipment_unit_category', 'eqm_id', $oldId),
            'old inspections' => $count('inspections', 'ins_eqm_id', $oldId),
            'maintenance inspections' => $oldCode === '' ? 0 : $count('maintenance_inspections', 'equipment_prc_code', $oldCode),
            'AIMS inspections' => $oldCode === '' ? 0 : $count('aims_inspections', 'equipment_prc_code', $oldCode),
        ]);
    }

    /**
     * @param  array<string, int>  $links
     */
    private function describeLinks(array $links): string
    {
        return $links === [] ? '—' : collect($links)->map(fn (int $n, string $kind): string => "{$n} {$kind}")->implode(', ');
    }

    /**
     * Points everything attached to the old record at the asset in service, so deleting the old record loses nothing.
     */
    private function moveLinks(int $oldId, int $currentId, string $oldCode, string $currentCode): void
    {
        $move = function (string $table, string $column) use ($oldId, $currentId): void {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                DB::table($table)->where($column, $oldId)->update([$column => $currentId]);
            }
        };

        $move('work_orders', 'wo_eqm_id');
        $move('maintenance_tasks', 'mt_eqm_id');
        $move('asset_movements', 'asset_id');
        $move('asset_tags', 'asset_parent_id');
        $move('inspections', 'ins_eqm_id');
        $move('equipment_units', 'parent_id');

        // A schedule the current asset already has for the same department and task is not copied twice.
        if (Schema::hasTable('equipment_tasks_schedules')) {
            foreach (DB::table('equipment_tasks_schedules')->where('ets_eqm_id', $oldId)->get(['ets_id', 'ets_dep_id', 'ets_task_id']) as $schedule) {
                $exists = DB::table('equipment_tasks_schedules')->where('ets_eqm_id', $currentId)->where('ets_dep_id', $schedule->ets_dep_id)->where('ets_task_id', $schedule->ets_task_id)->exists();
                $exists
                    ? DB::table('equipment_tasks_schedules')->where('ets_id', $schedule->ets_id)->delete()
                    : DB::table('equipment_tasks_schedules')->where('ets_id', $schedule->ets_id)->update(['ets_eqm_id' => $currentId]);
            }
        }

        if (Schema::hasTable('equipment_unit_category')) {
            foreach (DB::table('equipment_unit_category')->where('eqm_id', $oldId)->pluck('eqmc_id') as $categoryId) {
                DB::table('equipment_unit_category')->insertOrIgnore(['eqm_id' => $currentId, 'eqmc_id' => $categoryId]);
            }
        }

        // Inspections store the asset by code (text).
        foreach (['maintenance_inspections', 'aims_inspections'] as $table) {
            if ($oldCode !== '' && Schema::hasTable($table) && Schema::hasColumn($table, 'equipment_prc_code')) {
                DB::table($table)->where('equipment_prc_code', $oldCode)->update(['equipment_prc_code' => $currentCode]);
            }
        }
    }

    /**
     * @param  list<array{group: string, old: object, current: object, evidence: string}>  $pairs
     */
    private function writeReport(array $pairs): string
    {
        $directory = storage_path('app/asset-imports');
        File::ensureDirectoryExists($directory);
        $path = $directory.'/'.now()->format('Ymd_His').'_removed_duplicate_assets.csv';

        $handle = fopen($path, 'w');
        fputcsv($handle, ['group', 'old_eqm_id', 'old_code', 'old_name', 'current_eqm_id', 'current_code', 'current_name', 'evidence'], escape: '');

        foreach ($pairs as $pair) {
            fputcsv($handle, [
                $pair['group'],
                $pair['old']->eqm_id, $pair['old']->eqm_prc_code, $pair['old']->eqm_name,
                $pair['current']->eqm_id, $pair['current']->eqm_prc_code, $pair['current']->eqm_name,
                $pair['evidence'],
            ], escape: '');
        }

        fclose($handle);

        return $path;
    }
}
