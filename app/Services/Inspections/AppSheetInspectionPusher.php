<?php

namespace App\Services\Inspections;

use App\Models\Equipment;
use App\Models\InspectionChecklist;
use App\Models\MaintenanceInspection;
use App\Models\MaintenanceInspectionLog;
use App\Services\AppSheet\AppSheetClient;
use App\Services\AppSheet\AppSheetException;
use Carbon\CarbonInterface;

/**
 * Sends an inspection created or cancelled in EMS to AppSheet through the API.
 *
 * Every step first looks up what AppSheet already has, so running it again after a failure or timeout never adds
 * a row twice. A cancel edits the same inspection row (status Cancelled + reason) and adds a log row: nothing is
 * ever deleted in AppSheet.
 */
class AppSheetInspectionPusher
{
    public function __construct(private readonly AppSheetClient $client) {}

    /**
     * @throws AppSheetException
     */
    public function push(MaintenanceInspection $inspection): void
    {
        if ($inspection->appsheet_id === null) {
            throw new AppSheetException("Inspection {$inspection->inspection_no} has no AppSheet id.");
        }

        if ($inspection->appsheet_created_at === null) {
            $this->create($inspection);
            $inspection->forceFill(['appsheet_created_at' => now()])->save();
        }

        if ($inspection->isCancelled() && $inspection->appsheet_cancelled_at === null) {
            $this->cancel($inspection);
            $inspection->forceFill(['appsheet_cancelled_at' => now()])->save();
        }
    }

    private function create(MaintenanceInspection $inspection): void
    {
        $id = $inspection->appsheet_id;
        $runAs = $inspection->requested_by;

        if ($this->client->find('insps', '[insp_id] = '.AppSheetClient::quote($id)) === []) {
            $this->client->add('insps', [$this->inspectionRow($inspection)], $runAs);
        }

        $this->addMissing('insp_technicians', 'inspt_insp_id', $id, 'inspt_technician_email', array_map(
            fn (string $email): array => ['inspt_id' => AppSheetClient::newId(), 'inspt_insp_id' => $id, 'inspt_technician_email' => $email],
            $inspection->technicianEmails(),
        ), $runAs);

        $this->addMissing('insp_verifiers', 'inspv_insp_id', $id, 'inspv_insp_uid', array_map(
            fn (string $email): array => ['inspv_id' => AppSheetClient::newId(), 'inspv_insp_id' => $id, 'inspv_insp_uid' => $email],
            $inspection->verifierEmails(),
        ), $runAs);

        if (config('services.appsheet.ems_adds_items')) {
            $this->addMissing('insp_items', 'inspi_insp_id', $id, 'inspi_id', $inspection->items()->get()
                ->filter(fn ($item): bool => $item->appsheet_id !== null)
                ->map(fn ($item): array => ['inspi_id' => $item->appsheet_id, 'inspi_insp_id' => $id, 'inspi_task' => $item->task])
                ->values()->all(), $runAs);
        }

        $this->pushLogs($inspection, 'Created');
    }

    private function cancel(MaintenanceInspection $inspection): void
    {
        $runAs = $inspection->logs()->where('action', 'Cancelled')->latest('logged_at')->value('performed_by');

        $this->client->edit('insps', [[
            'insp_id' => $inspection->appsheet_id,
            'insp_status_id' => MaintenanceInspection::CODE_CANCELLED,
            'insp_cancel_remarks' => (string) $inspection->cancel_remarks,
        ]], $runAs);

        $this->pushLogs($inspection, 'Cancelled');
    }

    /**
     * The inspection row as AppSheet's "Create" left it: status Pending - Tech Submission, the technician and
     * verifier steps pending, the template's item ids listed. There is no work order.
     *
     * @return array<string, string>
     */
    private function inspectionRow(MaintenanceInspection $inspection): array
    {
        $checklist = $inspection->checklist;

        return [
            'insp_id' => $inspection->appsheet_id,
            'insp_no' => $inspection->inspection_no,
            'insp_status_id' => MaintenanceInspection::CODE_PENDING_TECH,
            'insp_dep_id' => (string) $inspection->department_code,
            'insp_eqm_id' => (string) ($inspection->equipment_id ?? Equipment::query()->where('eqm_prc_code', $inspection->equipment_prc_code)->value('eqm_id')),
            'insp_checklist_temp_id' => (string) $checklist?->appsheet_id,
            'insp_checklist_temp_items' => $checklist instanceof InspectionChecklist ? $checklist->items()->pluck('appsheet_id')->implode(' , ') : '',
            'insp_asset_admin_manager_note' => (string) $inspection->asset_admin_manager_note,
            'insp_req_by' => (string) $inspection->requested_by,
            'insp_req_at' => self::sheetDate($inspection->requested_at),
            'insp_manager_technicians' => implode(' , ', $inspection->technicianEmails()),
            'insp_manager_verifiers' => implode(' , ', $inspection->verifierEmails()),
            'insp_tech_status_id' => MaintenanceInspection::CODE_PENDING_TECH,
            'insp_verifier_status_id' => MaintenanceInspection::CODE_PENDING_VERIFIER,
        ];
    }

    private function pushLogs(MaintenanceInspection $inspection, string $action): void
    {
        if (! config('services.appsheet.ems_adds_logs')) {
            return;
        }

        $id = $inspection->appsheet_id;

        $logs = $inspection->logs()->where('action', $action)->whereNotNull('appsheet_id')->get();

        $this->addMissing('insp_logs', 'inspl_insp_id', $id, 'inspl_id', $logs
            ->map(fn (MaintenanceInspectionLog $log): array => [
                'inspl_id' => $log->appsheet_id,
                'inspl_insp_id' => $id,
                'inspl_last_action' => (string) $log->action,
                'inspl_status' => (string) $log->status,
                'inspl_remarks' => (string) $log->remarks,
                'inspl_by' => (string) $log->performed_by,
                'inspl_ts' => self::sheetDate($log->logged_at),
            ])
            ->values()->all(), $logs->first()?->performed_by);
    }

    /**
     * Adds the rows AppSheet does not have yet for this inspection, compared on $compareColumn
     * (the row id, or the email for technicians and verifiers).
     *
     * @param  list<array<string, string>>  $rows
     */
    private function addMissing(string $table, string $parentColumn, string $parentId, string $compareColumn, array $rows, ?string $runAs): void
    {
        if ($rows === []) {
            return;
        }

        $existing = collect($this->client->find($table, "[{$parentColumn}] = ".AppSheetClient::quote($parentId)))
            ->map(fn (array $row): string => strtolower(trim((string) ($row[$compareColumn] ?? ''))))
            ->flip();

        $this->client->add($table, array_values(array_filter(
            $rows,
            fn (array $row): bool => ! $existing->has(strtolower(trim($row[$compareColumn]))),
        )), $runAs);
    }

    /** AppSheet (locale en-US) reads dates as month/day/year, in the app's time zone. */
    public static function sheetDate(?CarbonInterface $date): string
    {
        return $date === null ? '' : $date->copy()->setTimezone(config('app.timezone'))->format('n/j/Y G:i:s');
    }
}
