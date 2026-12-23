<?php

namespace App\Services\ArrivalReports;

use App\Models\AppUser;
use App\Models\ArrivalReport;
use App\Models\ArrivalReportLog;
use App\Models\ArrivalReportResponse;
use App\Models\AssetMovement;
use App\Models\Department;
use App\Models\Equipment;
use App\Models\Lessee;
use App\Models\LifecycleLog;
use App\Models\Location;
use App\Models\WorkOrder;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The rules of the Equipment Arrival Report: making one, each department it was sent to answering it, and the answer
 * going back to Pending when its work order is cancelled or rejected. Everything that happens is written to the
 * report's history.
 */
class ArrivalReportService
{
    /** A work order in one of these states no longer counts as the department's answer. */
    public const ENDED_WORK_ORDER_STATUSES = ['cnc', 'rej'];

    public function __construct(private readonly ArrivalReportNotifier $notifier) {}

    /**
     * @return Collection<int, Department>
     */
    public function maintenanceDepartments(): Collection
    {
        return Department::query()->where('is_maintenance', true)->orderBy('dep_id')->get();
    }

    public function isMaintenanceDepartment(?int $departmentId): bool
    {
        return $departmentId !== null
            && Department::query()->whereKey($departmentId)->where('is_maintenance', true)->exists();
    }

    /**
     * A maintenance department's people see only their own department's answer and history. Everyone else (the asset
     * team, super admins) sees every department: null.
     */
    public function visibleDepartmentId(?AppUser $user): ?int
    {
        if ($user === null || $user->hasRole('super_admin') || $user->user_dep_id === null) {
            return null;
        }

        return $this->isMaintenanceDepartment((int) $user->user_dep_id) ? (int) $user->user_dep_id : null;
    }

    /**
     * What the form starts with for a unit: its latest arrival that has no report yet, and the lessee of its latest
     * deployment. Everything stays editable.
     *
     * @return array<string, mixed>
     */
    public function defaultsFor(Equipment $asset, ?AssetMovement $trip = null): array
    {
        $trip ??= $this->latestTripWithoutReport($asset);

        $lessee = LifecycleLog::query()
            ->where('asset_id', $asset->getKey())
            ->deployments()
            ->whereNotNull('lessee_id')
            ->when($trip?->time_in, fn (Builder $logs, $timeIn) => $logs->where('logged_at', '<=', $timeIn))
            ->latest('logged_at')
            ->first();

        return [
            'asset_id' => $asset->getKey(),
            'asset_movement_id' => $trip?->getKey(),
            'report_date' => now()->toDateString(),
            'pulled_out_at' => $trip?->time_out?->toDateString(),
            'arrived_at' => $trip?->time_in?->toDateString(),
            'yard_id' => $trip?->yard_in_id,
            'lessee_id' => $lessee?->lessee_id,
        ];
    }

    public function latestTripWithoutReport(Equipment $asset): ?AssetMovement
    {
        return AssetMovement::query()
            ->where('asset_id', $asset->getKey())
            ->whereNotNull('time_in')
            ->whereNull('disregarded_at')
            ->whereDoesntHave('arrivalReport')
            ->latest('time_in')
            ->first();
    }

    /**
     * Whether a trip may get an arrival report: it has a time in, was not disregarded, is pending acknowledgement or
     * acknowledged, and has no report yet.
     */
    public function canReportTrip(AssetMovement $trip): bool
    {
        return $trip->time_in !== null
            && in_array($trip->status, [AssetMovement::STATUS_PENDING_ACKNOWLEDGEMENT, AssetMovement::STATUS_ACKNOWLEDGED], true)
            && ! $trip->arrivalReport()->exists();
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws DomainException
     */
    public function create(array $data, AppUser $by): ArrivalReport
    {
        $asset = Equipment::query()->find($data['asset_id'] ?? null);

        if ($asset === null || ! $asset->isMovementTracked()) {
            throw new DomainException('Only equipment and service vehicles have arrival reports.');
        }

        if (! empty($data['asset_movement_id'])) {
            $trip = AssetMovement::query()->find($data['asset_movement_id']);

            if ($trip === null || (int) $trip->asset_id !== (int) $asset->getKey()) {
                throw new DomainException('That trip does not belong to this unit.');
            }

            if (! $this->canReportTrip($trip)) {
                throw new DomainException('This trip cannot get an arrival report: it needs a time in, must not be disregarded, and must not have a report already.');
            }
        }

        $departmentIds = $this->departmentsToSendTo($data);

        $report = DB::transaction(function () use ($data, $by, $asset, $departmentIds): ArrivalReport {
            $report = ArrivalReport::query()->create($this->attributes($data) + [
                'asset_id' => $asset->getKey(),
                'asset_movement_id' => $data['asset_movement_id'] ?? null,
                'created_by' => $by->getKey(),
                'created_by_name' => $by->full_name,
            ]);

            $this->sendTo($report, $departmentIds);

            $this->log($report, 'created', $report->needs_work_order ? 'Report created.' : 'Report created, for information only.', $by);

            return $report;
        });

        $this->notifier->reportCreated($report);

        return $report;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws DomainException when a department has already answered
     */
    public function update(ArrivalReport $report, array $data, AppUser $by): void
    {
        $added = DB::transaction(function () use ($report, $data, $by): array {
            $report = ArrivalReport::query()->lockForUpdate()->findOrFail($report->getKey());

            if (! $report->canBeEdited()) {
                throw new DomainException('A department has already answered this report, so it can no longer be changed.');
            }

            $neededWorkOrder = $report->needs_work_order;
            $report->update($this->attributes($data));

            $added = array_key_exists('department_ids', $data)
                ? $this->sendTo($report, $this->departmentsToSendTo($data))
                : [];

            if ($report->needs_work_order !== $neededWorkOrder) {
                $report->responses()->update(['status' => $this->unanswered($report)]);

                // Departments that only had it for information are now asked to answer, so all of them are told.
                if ($report->needs_work_order) {
                    $added = $report->responses()->pluck('department_id')->map(fn ($id): int => (int) $id)->all();
                }
            }

            $this->log($report, 'edited', 'Report edited.', $by);

            return $added;
        });

        if ($added !== []) {
            $this->notifier->reportSent($report->refresh(), $added);
        }
    }

    /**
     * The department says a work order made for this report. It is linked, and the department's answer becomes
     * "Work order".
     *
     * @param  list<int>  $workOrderIds
     *
     * @throws DomainException
     */
    public function linkWorkOrders(ArrivalReport $report, int $departmentId, array $workOrderIds, AppUser $by): void
    {
        $this->assertDepartment($departmentId);
        $this->assertAsked($report, $departmentId);

        if ($workOrderIds === []) {
            throw new DomainException('Choose at least one work order.');
        }

        DB::transaction(function () use ($report, $departmentId, $workOrderIds, $by): void {
            $workOrders = WorkOrder::query()->whereIn('wo_id', $workOrderIds)->lockForUpdate()->get();

            foreach ($workOrders as $workOrder) {
                $this->assertLinkable($report, $departmentId, $workOrder);
            }

            if ($workOrders->count() !== count(array_unique($workOrderIds))) {
                throw new DomainException('One of the chosen work orders does not exist.');
            }

            foreach ($workOrders as $workOrder) {
                $workOrder->forceFill(['wo_arrival_report_id' => $report->getKey()])->save();
            }

            $this->respond($report, $departmentId, ArrivalReportResponse::WORK_ORDER, null, $by);
            $this->log($report, 'work_order_linked', 'Work order '.$workOrders->pluck('wo_no')->implode(', ').' made.', $by, $departmentId);
        });
    }

    /**
     * A work order was just created from the report ("Create work order"): link it and record the answer.
     */
    public function recordCreatedWorkOrder(ArrivalReport $report, WorkOrder $workOrder, AppUser $by): void
    {
        $this->assertDepartment((int) $workOrder->wo_dep_id);

        DB::transaction(function () use ($report, $workOrder, $by): void {
            $workOrder->forceFill(['wo_arrival_report_id' => $report->getKey()])->save();

            $this->respond($report, (int) $workOrder->wo_dep_id, ArrivalReportResponse::WORK_ORDER, null, $by);
            $this->log($report, 'work_order_created', "Work order {$workOrder->wo_no} created.", $by, (int) $workOrder->wo_dep_id);
        });
    }

    /**
     * The department says no work order is needed. Work orders it had linked are unlinked (not cancelled).
     *
     * @throws DomainException
     */
    public function markNotNeeded(ArrivalReport $report, int $departmentId, ?string $reason, AppUser $by): void
    {
        $this->assertDepartment($departmentId);
        $this->assertAsked($report, $departmentId);

        $reason = filled($reason) ? trim($reason) : null;

        DB::transaction(function () use ($report, $departmentId, $reason, $by): void {
            $linked = WorkOrder::query()
                ->where('wo_arrival_report_id', $report->getKey())
                ->where('wo_dep_id', $departmentId)
                ->lockForUpdate()
                ->get();

            foreach ($linked as $workOrder) {
                $workOrder->forceFill(['wo_arrival_report_id' => null])->save();
            }

            $this->respond($report, $departmentId, ArrivalReportResponse::NOT_NEEDED, $reason, $by);

            $unlinked = $linked->isEmpty() ? '' : ' Unlinked '.$linked->pluck('wo_no')->implode(', ').' (not cancelled).';
            $why = $reason === null ? '' : ": {$reason}";
            $this->log($report, 'not_needed', "No work order needed{$why}.{$unlinked}", $by, $departmentId);
        });
    }

    /**
     * A work order linked to a report was cancelled or rejected. If it was the department's only active one, the
     * department's answer goes back to Pending and its managers are told.
     */
    public function handleWorkOrderEnded(WorkOrder $workOrder): void
    {
        if ($workOrder->wo_arrival_report_id === null || ! in_array($workOrder->wo_status_id, self::ENDED_WORK_ORDER_STATUSES, true)) {
            return;
        }

        $reopened = DB::transaction(function () use ($workOrder): ?ArrivalReportResponse {
            $response = ArrivalReportResponse::query()
                ->where('arrival_report_id', $workOrder->wo_arrival_report_id)
                ->where('department_id', $workOrder->wo_dep_id)
                ->lockForUpdate()
                ->first();

            if ($response === null || $response->status !== ArrivalReportResponse::WORK_ORDER) {
                return null;
            }

            $stillActive = WorkOrder::query()
                ->where('wo_arrival_report_id', $workOrder->wo_arrival_report_id)
                ->where('wo_dep_id', $workOrder->wo_dep_id)
                ->whereNotIn('wo_status_id', self::ENDED_WORK_ORDER_STATUSES)
                ->exists();

            if ($stillActive) {
                return null;
            }

            $response->update(['status' => ArrivalReportResponse::PENDING, 'reason' => null]);

            $what = $workOrder->wo_status_id === 'cnc' ? 'cancelled' : 'rejected';
            $this->log($response->report, 'reopened', "Work order {$workOrder->wo_no} was {$what}, so the answer is back to Pending.", null, (int) $workOrder->wo_dep_id);

            return $response;
        });

        if ($reopened !== null) {
            $this->notifier->reopened($reopened->report, $reopened->department_id, $workOrder);
        }
    }

    public function log(ArrivalReport $report, string $event, string $message, ?AppUser $by = null, ?int $departmentId = null): ArrivalReportLog
    {
        return $report->logs()->create([
            'department_id' => $departmentId,
            'event' => $event,
            'message' => $message,
            'user_id' => $by?->getKey(),
            'user_name' => $by?->full_name,
            'logged_at' => now(),
        ]);
    }

    private function respond(ArrivalReport $report, int $departmentId, string $status, ?string $reason, AppUser $by): void
    {
        $report->responses()->updateOrCreate(
            ['department_id' => $departmentId],
            [
                'status' => $status,
                'reason' => $reason,
                'responded_by' => $by->getKey(),
                'responded_by_name' => $by->full_name,
                'responded_at' => now(),
            ],
        );
    }

    private function assertDepartment(int $departmentId): void
    {
        if (! $this->isMaintenanceDepartment($departmentId)) {
            throw new DomainException('Only a maintenance department answers an arrival report.');
        }
    }

    /**
     * The maintenance departments chosen on the form to receive the report.
     *
     * @param  array<string, mixed>  $data
     * @return list<int>
     *
     * @throws DomainException
     */
    private function departmentsToSendTo(array $data): array
    {
        $chosen = array_values(array_unique(array_map('intval', (array) ($data['department_ids'] ?? []))));
        $maintenance = $this->maintenanceDepartments()->map(fn (Department $department): int => (int) $department->getKey())->all();

        if ($chosen === [] || array_diff($chosen, $maintenance) !== []) {
            throw new DomainException('Choose the maintenance department that will receive the report.');
        }

        return $chosen;
    }

    /**
     * Each department the report is sent to gets its own row, waiting for an answer unless the report is for
     * information only; one that is no longer chosen loses its own. Only
     * used while nobody has answered.
     *
     * @param  list<int>  $departmentIds
     * @return list<int> the departments that did not have the report before
     */
    private function sendTo(ArrivalReport $report, array $departmentIds): array
    {
        $current = $report->responses()->pluck('department_id')->map(fn ($id): int => (int) $id)->all();
        $added = array_values(array_diff($departmentIds, $current));

        $report->responses()->whereNotIn('department_id', $departmentIds)->delete();

        foreach ($added as $departmentId) {
            $report->responses()->create(['department_id' => $departmentId, 'status' => $this->unanswered($report)]);
        }

        return $added;
    }

    private function unanswered(ArrivalReport $report): string
    {
        return $report->needs_work_order ? ArrivalReportResponse::PENDING : ArrivalReportResponse::FOR_INFO;
    }

    /**
     * @throws DomainException
     */
    private function assertAsked(ArrivalReport $report, int $departmentId): void
    {
        if (! $report->needs_work_order) {
            throw new DomainException('This report is for information only, so there is nothing to answer.');
        }

        if (! $report->responses()->where('department_id', $departmentId)->exists()) {
            throw new DomainException('This report was not sent to your department.');
        }
    }

    /**
     * @throws DomainException
     */
    private function assertLinkable(ArrivalReport $report, int $departmentId, WorkOrder $workOrder): void
    {
        if ((int) $workOrder->wo_eqm_id !== (int) $report->asset_id) {
            throw new DomainException("Work order {$workOrder->wo_no} is for another unit.");
        }

        if ((int) $workOrder->wo_dep_id !== $departmentId) {
            throw new DomainException("Work order {$workOrder->wo_no} belongs to another department.");
        }

        if (in_array($workOrder->wo_status_id, self::ENDED_WORK_ORDER_STATUSES, true)) {
            throw new DomainException("Work order {$workOrder->wo_no} was cancelled or rejected.");
        }

        if ($workOrder->wo_arrival_report_id !== null && (int) $workOrder->wo_arrival_report_id !== (int) $report->getKey()) {
            throw new DomainException("Work order {$workOrder->wo_no} is already linked to another arrival report.");
        }
    }

    /**
     * The report's own fields, with the lessee and yard names kept beside their ids.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $attributes = array_intersect_key($data, array_flip([
            'report_date', 'lessee_id', 'operator_name', 'pulled_out_at', 'arrived_at', 'yard_id',
            'problem_during_operation', 'problem_during_travel', 'damages', 'reported_by_name', 'needs_work_order',
        ]));

        $attributes['lessee_name'] = filled($attributes['lessee_id'] ?? null) ? Lessee::query()->whereKey($attributes['lessee_id'])->value('company_name') : null;
        $attributes['yard_name'] = filled($attributes['yard_id'] ?? null) ? Location::query()->whereKey($attributes['yard_id'])->value('name') : null;

        return $attributes;
    }

    /**
     * Never let a failure to tell people stop the report from being saved.
     */
    public static function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
