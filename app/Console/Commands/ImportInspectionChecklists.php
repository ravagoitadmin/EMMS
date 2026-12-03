<?php

namespace App\Console\Commands;

use App\Models\InspectionChecklist;
use App\Services\Google\GoogleSheetReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ImportInspectionChecklists extends Command
{
    protected $signature = 'inspections:import-checklists
        {--execute : Really import; without it the command only shows what it would do}';

    protected $description = 'Copy the checklist templates from the AppSheet sheet (checklists / checklist_items) into EMS, keeping their AppSheet ids';

    /**
     * Run once when templates move to EMS. Templates already in EMS (same chk_id) are updated from the sheet; items
     * keep the sheet's order. After this, templates are edited in EMS only.
     */
    public function handle(GoogleSheetReader $reader): int
    {
        try {
            $tabs = $reader->rowsOfSheets([
                'checklists' => ['chk_id', 'chk_name', 'chk_type', 'chk_dep_code'],
                'checklist_items' => ['chki_id', 'chki_name', 'chki_chk_id'],
            ]);
        } catch (Throwable $exception) {
            $this->error("Could not read the sheet: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $itemsByChecklist = collect($tabs['checklist_items'])
            ->filter(fn (array $row): bool => $row['chki_id'] !== null && $row['chki_name'] !== null && $row['chki_chk_id'] !== null)
            ->groupBy('chki_chk_id');

        $templates = collect($tabs['checklists'])
            ->filter(fn (array $row): bool => $row['chk_id'] !== null && $row['chk_name'] !== null && $row['chk_dep_code'] !== null)
            ->unique('chk_id')
            ->values();

        $existing = InspectionChecklist::query()->pluck('id', 'appsheet_id');

        $this->table(['AppSheet id', 'Name', 'Type', 'Department', 'Items', 'In EMS'], $templates->map(fn (array $row): array => [
            $row['chk_id'], $row['chk_name'], $row['chk_type'] ?? 'poi', $row['chk_dep_code'],
            count($itemsByChecklist->get($row['chk_id'], [])),
            $existing->has($row['chk_id']) ? 'update' : 'new',
        ])->all());

        $skipped = count($tabs['checklists']) - $templates->count();

        if ($skipped > 0) {
            $this->warn("{$skipped} row(s) without id, name or department are skipped.");
        }

        if (! $this->option('execute')) {
            $this->info('Preview only. Run again with --execute to import.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($templates, $itemsByChecklist): void {
            foreach ($templates as $row) {
                $checklist = InspectionChecklist::query()->updateOrCreate(
                    ['appsheet_id' => $row['chk_id']],
                    [
                        'name' => $row['chk_name'],
                        'type' => array_key_exists((string) $row['chk_type'], InspectionChecklist::TYPES) ? $row['chk_type'] : 'poi',
                        'department_code' => strtoupper($row['chk_dep_code']),
                        // It came from AppSheet, so AppSheet already has it.
                        'push_state' => InspectionChecklist::PUSH_SENT,
                        'pushed_at' => now(),
                    ],
                );

                foreach ($itemsByChecklist->get($row['chk_id'], collect())->values() as $position => $item) {
                    $checklist->items()->updateOrCreate(
                        ['appsheet_id' => $item['chki_id']],
                        ['name' => $item['chki_name'], 'sort_order' => $position + 1],
                    );
                }
            }
        });

        $this->info("Imported {$templates->count()} template(s).");

        return self::SUCCESS;
    }
}
