<?php

namespace App\Services\Inspections;

use App\Models\AimsInspection;
use App\Models\MaintenanceInspection;
use App\Models\SyncAuditLog;
use App\Services\Google\GoogleSheetReader;
use App\Services\Inspections\AppSheetInspectionSync as Sync;
use InvalidArgumentException;
use Throwable;

/**
 * Runs one inspection sync end to end. Maintenance: every inspection, open or closed, is added or updated (every
 * minute). AIMS: closed inspections are imported once (daily). Used by the scheduled command and the sync manager pages.
 */
class InspectionSyncRunner
{
    public const MAINTENANCE = 'maintenance';

    public const AIMS = 'aims';

    public const KINDS = [self::MAINTENANCE, self::AIMS];

    public function __construct(
        private readonly GoogleSheetReader $reader,
        private readonly Sync $sync,
        private readonly MaintenanceInspectionSync $maintenanceSync,
    ) {}

    /**
     * Whether a run did anything worth recording. The maintenance sync runs every minute, so its quiet runs are not
     * written to the audit or activity log.
     *
     * @param  array{imported: int, failed: int, updated?: int}  $result
     */
    public static function changedSomething(array $result): bool
    {
        return $result['imported'] > 0 || ($result['updated'] ?? 0) > 0 || $result['failed'] > 0;
    }

    /**
     * @param  'maintenance'|'aims'  $kind
     * @return array{sheet: string, rows: int, open: int, closed: int, skipped: int, imported: int, unresolved_equipment: int, failed: int}
     *
     * @throws Throwable when the sheet cannot be read; a failed audit row is written first
     */
    public function run(string $kind, bool $dryRun = false): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Unknown inspection sync kind [{$kind}].");
        }

        $sheet = $kind === self::MAINTENANCE ? 'insps' : 'ainsps';

        try {
            $result = $kind === self::MAINTENANCE ? $this->maintenance($dryRun) : $this->aims($dryRun);
        } catch (Throwable $exception) {
            $this->audit($sheet, 0, null, 'failed', $exception->getMessage(), $dryRun);

            throw $exception;
        }

        if ($kind === self::MAINTENANCE && ! self::changedSomething($result)) {
            return ['sheet' => $sheet] + $result;
        }

        $this->audit(
            $sheet,
            $result['imported'] + ($result['updated'] ?? 0),
            $result['rows'],
            $result['failed'] > 0 ? 'failed' : 'success',
            $result['failed'] > 0 ? "{$result['failed']} inspection(s) could not be saved; see the log." : null,
            $dryRun,
        );

        return ['sheet' => $sheet] + $result;
    }

    /**
     * Every maintenance inspection, open or closed: new ones are added, changed ones updated (all tabs are read in
     * one Google request).
     *
     * @return array{rows: int, open: int, closed: int, skipped: int, imported: int, updated: int, unresolved_equipment: int, failed: int}
     */
    private function maintenance(bool $dryRun): array
    {
        $tabs = $this->reader->rowsOfSheets([
            'insps' => MaintenanceInspectionSync::INSPECTION_COLUMNS,
            'insp_items' => MaintenanceInspectionSync::ITEM_COLUMNS,
            'insp_logs' => MaintenanceInspectionSync::LOG_COLUMNS,
            'statuses' => Sync::STATUS_COLUMNS,
            'actions' => Sync::ACTION_COLUMNS,
            'checklists' => Sync::CHECKLIST_COLUMNS,
        ]);

        $lookups = $this->sync->buildLookups(
            $tabs['statuses'],
            $tabs['actions'],
            $tabs['checklists'],
            $this->sync->departmentLookup(),
            $this->sync->equipmentLookup(array_column($tabs['insps'], 'insp_eqm_id')),
        );

        $result = $this->maintenanceSync->sync($tabs['insps'], $tabs['insp_items'], $tabs['insp_logs'], $lookups, $dryRun);

        return [
            'rows' => $result['rows'],
            'open' => $result['open'],
            'closed' => $result['closed'],
            'skipped' => $result['unchanged'],
            'imported' => $result['created'],
            'updated' => $result['updated'],
            'unresolved_equipment' => $result['unresolved_equipment'],
            'failed' => $result['failed'],
        ];
    }

    /**
     * @return array{rows: int, open: int, closed: int, skipped: int, imported: int, unresolved_equipment: int, failed: int}
     */
    private function aims(bool $dryRun): array
    {
        $inspections = $this->reader->rows('ainsps', Sync::AIMS_COLUMNS);
        $items = $this->reader->rows('ainsp_items', Sync::AIMS_ITEM_COLUMNS);
        $logs = $this->reader->rows('ainsp_logs', Sync::AIMS_LOG_COLUMNS);

        $lookups = $this->sync->buildLookups(
            $this->reader->rows('statuses', Sync::STATUS_COLUMNS),
            $this->reader->rows('actions', Sync::ACTION_COLUMNS),
            [],
            [],
            $this->sync->equipmentLookup(array_column($inspections, 'ainsp_eqm_id')),
        );

        $planned = $this->sync->planAims($inspections, $items, $logs, $lookups);

        return $this->finish(AimsInspection::class, $planned, count($inspections), $dryRun, fn (array $plans): array => $this->sync->persistAims($plans));
    }

    /**
     * @param  class-string<MaintenanceInspection|AimsInspection>  $model
     * @param  array{plans: list<array<string, mixed>>, open: int, invalid: int, unresolved_equipment: int}  $planned
     * @param  callable(list<array<string, mixed>>): array{inserted: int, skipped: int, failed: int}  $persist
     * @return array{rows: int, open: int, closed: int, skipped: int, imported: int, unresolved_equipment: int, failed: int}
     */
    private function finish(string $model, array $planned, int $rows, bool $dryRun, callable $persist): array
    {
        $closed = count($planned['plans']);

        if ($dryRun) {
            $new = count($this->sync->onlyNew($model, $planned['plans']));
            $outcome = ['inserted' => $new, 'skipped' => $closed - $new, 'failed' => 0];
        } else {
            $outcome = $persist($planned['plans']);
        }

        return [
            'rows' => $rows,
            'open' => $planned['open'],
            'closed' => $closed,
            'skipped' => $outcome['skipped'],
            'imported' => $outcome['inserted'],
            'unresolved_equipment' => $planned['unresolved_equipment'],
            'failed' => $outcome['failed'],
        ];
    }

    private function audit(string $sheet, int $synced, ?int $lastRow, string $status, ?string $error, bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }

        SyncAuditLog::query()->create([
            'sheet_name' => $sheet,
            'synced_rows' => $synced,
            'last_row_processed' => $lastRow,
            'status' => $status,
            'error_message' => $error,
            'synced_at' => now(),
        ]);
    }
}
