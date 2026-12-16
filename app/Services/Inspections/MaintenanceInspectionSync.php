<?php

namespace App\Services\Inspections;

use App\Mail\InspectionActionRequiredMail;
use App\Models\InspectionChecklist;
use App\Models\MaintenanceInspection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Brings every maintenance inspection in the AppSheet sheet into EMS, whatever its status, every minute: new ones
 * are added, changed ones are updated (technician results, submit, verifier decision, logs), unchanged ones are
 * skipped by comparing a fingerprint of their sheet rows. Nothing is ever deleted from EMS.
 *
 * What EMS owns wins: an inspection cancelled in EMS whose cancel has not reached AppSheet yet keeps its EMS status.
 *
 * @phpstan-import-type Lookups from AppSheetInspectionSync
 */
class MaintenanceInspectionSync
{
    public const INSPECTION_COLUMNS = [
        'insp_id', 'insp_no', 'insp_status_id', 'insp_dep_id', 'insp_eqm_id', 'insp_checklist_temp_id',
        'insp_asset_admin_manager_note', 'insp_req_by', 'insp_req_at', 'insp_manager_action_id',
        'insp_manager_action_by', 'insp_manager_technicians', 'insp_manager_verifiers', 'insp_manager_remarks',
        'insp_tech_action_id', 'insp_tech_action_by', 'insp_tech_remarks', 'insp_verifier_action_id',
        'insp_verifier_action_by', 'insp_verifier_remarks', 'insp_cancel_remarks',
    ];

    public const ITEM_COLUMNS = ['inspi_id', 'inspi_insp_id', 'inspi_task', 'inspi_result', 'inspi_remarks'];

    public const LOG_COLUMNS = ['inspl_id', 'inspl_insp_id', 'inspl_last_action', 'inspl_status', 'inspl_remarks', 'inspl_by', 'inspl_ts'];

    /** Used when the "statuses" tab has no text for a status id. */
    private const FALLBACK_STATUS_TEXT = [
        'pim' => 'Pending - Manager Approval',
        'pitt' => MaintenanceInspection::STATUS_PENDING_TECH,
        'piv' => 'Pending - Verifier Approval',
        'clrd' => MaintenanceInspection::STATUS_COMPLETED,
        'cncld' => MaintenanceInspection::STATUS_CANCELLED,
    ];

    /**
     * @param  list<array<string, string|null>>  $inspections
     * @param  list<array<string, string|null>>  $items
     * @param  list<array<string, string|null>>  $logs
     * @param  Lookups  $lookups
     * @return array{rows: int, open: int, closed: int, created: int, updated: int, unchanged: int, invalid: int, unresolved_equipment: int, failed: int}
     */
    public function sync(array $inspections, array $items, array $logs, array $lookups, bool $dryRun = false): array
    {
        $itemsByInspection = $this->groupBy($items, 'inspi_insp_id');
        $logsByInspection = $this->groupBy($logs, 'inspl_insp_id');

        $result = ['rows' => count($inspections), 'open' => 0, 'closed' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'invalid' => 0, 'unresolved_equipment' => 0, 'failed' => 0];

        $rows = [];

        foreach ($inspections as $row) {
            $id = $row['insp_id'];

            if ($id === null || $row['insp_no'] === null || isset($rows[$id])) {
                $result['invalid']++;

                continue;
            }

            $rows[$id] = $row;
        }

        $existing = $this->existing(array_keys($rows), array_column($rows, 'insp_no'));
        $checklists = InspectionChecklist::query()->pluck('id', 'appsheet_id')->all();

        foreach ($rows as $id => $row) {
            $statusId = strtolower((string) $row['insp_status_id']);
            in_array($statusId, MaintenanceInspection::CLOSED_CODES, true) ? $result['closed']++ : $result['open']++;

            $sheetItems = $itemsByInspection[$id] ?? [];
            $sheetLogs = $logsByInspection[$id] ?? [];
            $hash = md5(json_encode([$row, $sheetItems, $sheetLogs], JSON_THROW_ON_ERROR));

            $local = $existing['by_id'][$id] ?? $existing['by_number'][$row['insp_no']] ?? null;

            if ($local !== null && $local->sheet_hash === $hash && $local->appsheet_id === $id) {
                $result['unchanged']++;

                continue;
            }

            $equipmentId = is_numeric($row['insp_eqm_id']) ? (int) $row['insp_eqm_id'] : null;
            $equipment = $equipmentId === null ? null : ($lookups['equipment'][$equipmentId] ?? null);

            if ($row['insp_eqm_id'] !== null && $equipment === null) {
                $result['unresolved_equipment']++;
            }

            if ($dryRun) {
                $local === null ? $result['created']++ : $result['updated']++;

                continue;
            }

            try {
                DB::transaction(fn () => $this->save($local, $id, $row, $statusId, $equipmentId, $equipment, $sheetItems, $sheetLogs, $hash, $lookups, $checklists));
                $local === null ? $result['created']++ : $result['updated']++;
            } catch (Throwable $exception) {
                report($exception);
                $result['failed']++;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, string|null>  $row
     * @param  array{prc: string|null, name: string|null}|null  $equipment
     * @param  list<array<string, string|null>>  $sheetItems
     * @param  list<array<string, string|null>>  $sheetLogs
     * @param  Lookups  $lookups
     * @param  array<string, int>  $checklists
     */
    private function save(?MaintenanceInspection $local, string $id, array $row, string $statusId, ?int $equipmentId, ?array $equipment, array $sheetItems, array $sheetLogs, string $hash, array $lookups, array $checklists): void
    {
        $logRows = $this->logRows($sheetLogs);
        $closed = in_array($statusId, MaintenanceInspection::CLOSED_CODES, true);
        $departmentCode = $row['insp_dep_id'];

        $attributes = [
            'appsheet_id' => $id,
            'inspection_no' => $row['insp_no'],
            'status' => $lookups['statuses'][$statusId] ?? self::FALLBACK_STATUS_TEXT[$statusId] ?? $row['insp_status_id'],
            'status_code' => $statusId === '' ? null : $statusId,
            'department_code' => $departmentCode,
            'department_name' => $departmentCode === null ? null : ($lookups['departments'][strtoupper($departmentCode)] ?? null),
            'checklist_name' => $row['insp_checklist_temp_id'] === null ? null : ($lookups['checklists'][$row['insp_checklist_temp_id']] ?? null),
            'inspection_checklist_id' => $checklists[$row['insp_checklist_temp_id'] ?? ''] ?? null,
            'requested_by' => $row['insp_req_by'],
            'requested_at' => $this->date($row['insp_req_at']),
            'asset_admin_manager_note' => $row['insp_asset_admin_manager_note'],
            'manager_action' => $this->lookup($lookups['actions'], $row['insp_manager_action_id']),
            'manager_action_by' => $row['insp_manager_action_by'],
            'manager_remarks' => $row['insp_manager_remarks'],
            'technicians' => $this->list($row['insp_manager_technicians']),
            'verifiers' => $this->list($row['insp_manager_verifiers']),
            'tech_action' => $this->lookup($lookups['actions'], $row['insp_tech_action_id']),
            'tech_action_by' => $row['insp_tech_action_by'],
            'tech_remarks' => $row['insp_tech_remarks'],
            'verifier_action' => $this->lookup($lookups['actions'], $row['insp_verifier_action_id']),
            'verifier_action_by' => $row['insp_verifier_action_by'],
            'verifier_remarks' => $row['insp_verifier_remarks'],
            'cancel_remarks' => $row['insp_cancel_remarks'],
            'closed_at' => $closed ? ($this->lastLogTime($logRows) ?? $local?->closed_at?->format('Y-m-d H:i:s') ?? now()->format('Y-m-d H:i:s')) : null,
            'sheet_hash' => $hash,
        ];

        // Equipment that cannot be found keeps what EMS already knows rather than being blanked.
        if ($equipment !== null || $local === null) {
            $attributes += [
                'equipment_id' => $equipment === null ? null : $equipmentId,
                'equipment_prc_code' => $equipment['prc'] ?? null,
                'equipment_name' => $equipment['name'] ?? null,
            ];
        }

        // Cancelled in EMS but AppSheet does not know yet: the sheet still shows the old status.
        if ($local?->hasUnsentCancel()) {
            unset($attributes['status'], $attributes['status_code'], $attributes['cancel_remarks'], $attributes['closed_at']);
            $attributes['sheet_hash'] = null;
        }

        $inspection = $local ?? new MaintenanceInspection;
        $previousCode = $local?->status_code;
        $inspection->fill($attributes)->save();

        $this->syncItems($inspection, $sheetItems);
        $this->syncLogs($inspection, $logRows);

        // One seen for the first time counts only if requested in the last day, so a first import emails nobody old.
        if ($local === null ? $inspection->requested_at?->gte(now()->subDay()) : $previousCode !== null && $previousCode !== $inspection->status_code) {
            InspectionActionRequiredMail::queueFor($inspection);
        }
    }

    /**
     * Updates the items AppSheet has, adds new ones and removes the ones it no longer has. Nothing is removed while
     * the sheet has no items for the inspection (they may not have been added yet).
     *
     * @param  list<array<string, string|null>>  $sheetItems
     */
    private function syncItems(MaintenanceInspection $inspection, array $sheetItems): void
    {
        $sheetItems = array_values(array_filter($sheetItems, fn (array $item): bool => $item['inspi_id'] !== null));

        if ($sheetItems === []) {
            return;
        }

        $local = $inspection->items()->get()->keyBy('appsheet_id');
        $keep = [];

        foreach ($sheetItems as $position => $item) {
            $values = [
                'task' => $item['inspi_task'],
                'result' => $this->result($item['inspi_result']),
                'remarks' => $item['inspi_remarks'],
            ];

            $existing = $local->get($item['inspi_id']);

            if ($existing === null) {
                $existing = $inspection->items()->create(['appsheet_id' => $item['inspi_id'], 'sort_order' => $position + 1] + $values);
            } else {
                $existing->fill($values)->save();
            }

            $keep[] = $existing->id;
        }

        $inspection->items()->whereNotIn('id', $keep)->delete();
    }

    /**
     * Adds the log rows EMS does not have yet and refreshes the others. Logs written by EMS (create, cancel) are never
     * removed, even before AppSheet has them.
     *
     * @param  list<array<string, string|null>>  $logRows
     */
    private function syncLogs(MaintenanceInspection $inspection, array $logRows): void
    {
        if ($logRows === []) {
            return;
        }

        $local = $inspection->logs()->get()->keyBy('appsheet_id');

        // Rows copied before log ids were kept are replaced by the same rows with their id.
        $inspection->logs()->whereNull('appsheet_id')->delete();

        foreach ($logRows as $log) {
            $existing = $local->get($log['appsheet_id']);

            $existing === null
                ? $inspection->logs()->create($log)
                : $existing->fill($log)->save();
        }
    }

    /**
     * @param  list<array<string, string|null>>  $sheetLogs
     * @return list<array<string, string|null>>
     */
    private function logRows(array $sheetLogs): array
    {
        $rows = array_map(fn (array $log): array => [
            'appsheet_id' => $log['inspl_id'],
            'action' => $log['inspl_last_action'],
            'status' => $log['inspl_status'],
            'remarks' => $log['inspl_remarks'],
            'performed_by' => $log['inspl_by'],
            'logged_at' => $this->date($log['inspl_ts']),
        ], array_values(array_filter($sheetLogs, fn (array $log): bool => $log['inspl_id'] !== null)));

        usort($rows, fn (array $a, array $b): int => strcmp((string) $a['logged_at'], (string) $b['logged_at']));

        return $rows;
    }

    /**
     * The EMS inspections matching the sheet rows, by AppSheet id or (rows copied before ids were kept) by number.
     *
     * @param  list<string>  $ids
     * @param  list<string>  $numbers
     * @return array{by_id: array<string, MaintenanceInspection>, by_number: array<string, MaintenanceInspection>}
     */
    private function existing(array $ids, array $numbers): array
    {
        $byId = [];
        $byNumber = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (MaintenanceInspection::query()->whereIn('appsheet_id', $chunk)->get() as $inspection) {
                $byId[$inspection->appsheet_id] = $inspection;
            }
        }

        foreach (array_chunk($numbers, 500) as $chunk) {
            foreach (MaintenanceInspection::query()->whereNull('appsheet_id')->whereIn('inspection_no', $chunk)->get() as $inspection) {
                $byNumber[$inspection->inspection_no] = $inspection;
            }
        }

        return ['by_id' => $byId, 'by_number' => $byNumber];
    }

    /**
     * @param  list<array<string, string|null>>  $rows
     * @return array<string, list<array<string, string|null>>>
     */
    private function groupBy(array $rows, string $column): array
    {
        $groups = [];

        foreach ($rows as $row) {
            if ($row[$column] !== null) {
                $groups[$row[$column]][] = $row;
            }
        }

        return $groups;
    }

    /**
     * @param  array<string, string>  $map
     */
    private function lookup(array $map, ?string $key): ?string
    {
        return $key === null ? null : ($map[$key] ?? null);
    }

    private function date(?string $value): ?string
    {
        return AppSheetInspectionSync::parseSheetDate($value)?->format('Y-m-d H:i:s');
    }

    /**
     * @param  list<array<string, string|null>>  $logs
     */
    private function lastLogTime(array $logs): ?string
    {
        $times = array_values(array_filter(array_column($logs, 'logged_at')));

        return $times === [] ? null : max($times);
    }

    /** "a@x.com , b@x.com" becomes "a@x.com, b@x.com". */
    private function list(?string $value): ?string
    {
        $parts = MaintenanceInspection::splitList($value);

        return $parts === [] ? null : implode(', ', $parts);
    }

    private function result(?string $value): ?string
    {
        return $value === null ? null : match (strtolower($value)) {
            'passed' => 'Passed',
            'failed' => 'Failed',
            'n/a', 'na' => 'N/A',
            default => $value,
        };
    }
}
