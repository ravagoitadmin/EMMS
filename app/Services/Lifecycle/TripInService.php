<?php

namespace App\Services\Lifecycle;

use App\Enums\LifecycleStatus;
use App\Models\AppUser;
use App\Models\ArrivalReport;
use App\Models\AssetMovement;
use App\Models\Equipment;
use App\Services\ArrivalReports\ArrivalReportService;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * "Trip In": an equipment unit (not a service vehicle or accessory) whose newest reading is a time in is back in a
 * yard (the scanner is at Valenzuela; a time in typed by hand can be any yard). It waits in Trip In, at that yard,
 * until the asset team verifies it (it becomes Available, optionally with the operator's arrival report) or rejects
 * it (a wrong scan: it goes back to the last status a person confirmed).
 *
 * Only the newest reading moves the unit (see ReadingChecks). An older time in still waiting can be verified or
 * rejected too; that only completes its record.
 */
class TripInService
{
    public const PERFORMER_NAME = 'System';

    public function __construct(
        private readonly ArrivalReportService $arrivalReports,
        private readonly ReadingChecks $checks,
    ) {}

    /**
     * @return bool whether the unit was moved to Trip In
     */
    public function markOnReturn(AssetMovement $movement): bool
    {
        if (! $this->tripCanMarkReturn($movement)) {
            return false;
        }

        return DB::transaction(function () use ($movement): bool {
            $asset = Equipment::query()->lockForUpdate()->find($movement->asset_id);

            if ($asset === null || ! $this->unitCanBeMarkedBy($asset, $movement)) {
                return false;
            }

            $previous = $asset->lifecycle_status_id;

            $asset->update([
                'lifecycle_status_id' => LifecycleStatus::TripIn->value,
                'location_id' => $movement->yard_in_id,
            ]);

            $asset->lifecycleLogs()->create([
                'asset_id' => $asset->getKey(),
                'action_id' => LifecycleStatus::TripIn->actionId(),
                'status_id' => LifecycleStatus::TripIn->value,
                'previous_status_id' => $previous,
                'deploy_to_loc_id' => $movement->yard_in_id,
                'remarks' => 'Timed in at the yard on '.$movement->time_in->format('M d, Y h:i A').($movement->isManualIn() ? ' (entered by hand).' : ' (RFID scan).'),
                'performed_by' => null,
                'performed_by_name' => self::PERFORMER_NAME,
                'logged_at' => $movement->time_in,
            ]);

            activity()
                ->performedOn($asset)
                ->withProperties([
                    'action_id' => LifecycleStatus::TripIn->actionId(),
                    'status_id' => LifecycleStatus::TripIn->value,
                    'location_id' => $movement->yard_in_id,
                    'asset_movement_id' => $movement->getKey(),
                ])
                ->log('Marked as Trip In (timed in at the yard)');

            $movement->markWaiting('in');

            return true;
        });
    }

    /**
     * A service vehicle has no Trip In (its status is not changed), but where it timed in is where it is now: its
     * location becomes that yard, as an equipment unit's does. Only the vehicle's latest trip counts, so an old or
     * late record cannot move a vehicle that has gone out again since.
     *
     * @return bool whether the vehicle's location was changed
     */
    public function placeServiceVehicleOnReturn(AssetMovement $movement): bool
    {
        return DB::transaction(function () use ($movement): bool {
            $vehicle = Equipment::query()->lockForUpdate()->find($movement->asset_id);

            if ($vehicle === null || ! $this->vehicleIsBehind($vehicle, $movement)) {
                return false;
            }

            $vehicle->update(['location_id' => $movement->yard_in_id]);

            return true;
        });
    }

    /**
     * Whether this time in would change its service vehicle's location now (used to preview the catch-up).
     */
    public function wouldPlaceServiceVehicleOnReturn(AssetMovement $movement): bool
    {
        $vehicle = Equipment::query()->find($movement->asset_id);

        return $vehicle !== null && $this->vehicleIsBehind($vehicle, $movement);
    }

    private function vehicleIsBehind(Equipment $vehicle, AssetMovement $movement): bool
    {
        if ($movement->time_in === null || $movement->yard_in_id === null || $movement->disregarded_at !== null
            || ! $vehicle->isServiceVehicle() || (int) $vehicle->location_id === (int) $movement->yard_in_id) {
            return false;
        }

        return ! AssetMovement::query()
            ->where('asset_id', $vehicle->getKey())
            ->whereKeyNot($movement->getKey())
            ->whereNull('disregarded_at')
            ->where(fn ($later) => $later->where('time_in', '>', $movement->time_in)->orWhere('time_out', '>', $movement->time_in))
            ->exists();
    }

    /**
     * Whether this time in would put its unit in Trip In now (used to preview the catch-up of older time ins).
     */
    public function wouldMarkOnReturn(AssetMovement $movement): bool
    {
        $asset = Equipment::query()->find($movement->asset_id);

        return $asset !== null && $this->tripCanMarkReturn($movement) && $this->unitCanBeMarkedBy($asset, $movement);
    }

    private function tripCanMarkReturn(AssetMovement $movement): bool
    {
        $onlyYards = config('asset_movements.available_yard_ids', []);

        return $movement->time_in !== null
            && $movement->yard_in_id !== null
            && $movement->disregarded_at === null
            && ($onlyYards === [] || in_array($movement->yard_in_id, $onlyYards, true))
            && ! $this->checks->isChecked($movement, 'in');
    }

    private function unitCanBeMarkedBy(Equipment $asset, AssetMovement $movement): bool
    {
        return $this->checks->canMove($asset, $movement, $movement->time_in, LifecycleStatus::TripIn);
    }

    /**
     * The trip that brought the unit back: its latest time in that was not disregarded.
     */
    public function tripFor(Equipment $asset): ?AssetMovement
    {
        return AssetMovement::query()
            ->where('asset_id', $asset->getKey())
            ->whereNotNull('time_in')
            ->whereNull('disregarded_at')
            ->latest('time_in')
            ->first();
    }

    /**
     * Whether this time in is the one the unit's Trip In status comes from, so checking it changes the unit.
     */
    public function isCurrent(Equipment $asset, ?AssetMovement $trip): bool
    {
        return $this->checks->isCurrent($asset, $trip, $this->tripFor($asset), LifecycleStatus::TripIn);
    }

    /**
     * For its newest reading the unit becomes Available where it timed in; for an older one only the history is
     * completed. With $arrivalReport, the operator's arrival report is created in the same step (all or nothing).
     *
     * @param  array<string, mixed>|null  $arrivalReport
     * @param  AssetMovement|null  $trip  the reading to verify; the unit's latest time in when not given
     *
     * @throws DomainException
     */
    public function verify(Equipment $asset, string $remarks, AppUser $by, ?array $arrivalReport = null, ?AssetMovement $trip = null): ?ArrivalReport
    {
        return DB::transaction(function () use ($asset, $remarks, $by, $arrivalReport, $trip): ?ArrivalReport {
            $locked = Equipment::query()->lockForUpdate()->findOrFail($asset->getKey());
            [$reading, $current] = $this->checks->reading($locked, $trip, $this->tripFor($locked), 'in', LifecycleStatus::TripIn);

            if ($current) {
                $locked->update(['lifecycle_status_id' => LifecycleStatus::Idle->value]);
            }

            $this->checks->record($reading, 'in', true, $remarks, $by);

            $this->log($locked, 'vtin', LifecycleStatus::Idle, $current ? $locked->location_id : $reading?->yard_in_id, $remarks, $by, $reading?->time_in);

            return $arrivalReport === null
                ? null
                : $this->arrivalReports->create(['asset_id' => $locked->getKey()] + $arrivalReport, $by);
        });
    }

    /**
     * The time in was wrong. For its newest reading the unit goes back to the last status a person confirmed (never
     * Trip Out): Deployed at the site and with the lessee of its latest deployment, or what it was in the yard. An
     * older one is only marked.
     *
     * @return LifecycleStatus|null the status the unit went back to, or null when its status was not changed
     *
     * @throws DomainException
     */
    public function reject(Equipment $asset, string $reason, AppUser $by, ?AssetMovement $trip = null): ?LifecycleStatus
    {
        return DB::transaction(function () use ($asset, $reason, $by, $trip): ?LifecycleStatus {
            $locked = Equipment::query()->lockForUpdate()->findOrFail($asset->getKey());
            [$reading, $current] = $this->checks->reading($locked, $trip, $this->tripFor($locked), 'in', LifecycleStatus::TripIn);

            $this->checks->record($reading, 'in', false, $reason, $by);

            if (! $current) {
                activity()
                    ->performedOn($locked)
                    ->causedBy($by)
                    ->withProperties(['asset_movement_id' => $reading?->getKey(), 'remarks' => $reason])
                    ->log('An older trip in was rejected (status not changed)');

                return null;
            }

            $before = $this->checks->statusBefore($locked, LifecycleStatus::TripIn);

            $locked->update([
                'lifecycle_status_id' => $before['status']->value,
                'location_id' => $before['location_id'],
            ]);

            $this->log($locked, 'rtin', $before['status'], $before['location_id'], $reason, $by, $reading?->time_in, $before['lessee_id']);

            return $before['status'];
        });
    }

    /**
     * A check is dated at the reading it is about, not when it was clicked, so the history stays in the order things
     * happened.
     */
    private function log(Equipment $asset, string $actionId, LifecycleStatus $status, ?int $locationId, string $remarks, AppUser $by, ?CarbonInterface $at, ?int $lesseeId = null): void
    {
        $asset->lifecycleLogs()->create([
            'asset_id' => $asset->getKey(),
            'action_id' => $actionId,
            'status_id' => $status->value,
            'deploy_to_loc_id' => $locationId,
            'lessee_id' => $lesseeId,
            'remarks' => $remarks,
            'performed_by' => $by->getKey(),
            'logged_at' => $at ?? now(),
        ]);

        activity()
            ->performedOn($asset)
            ->causedBy($by)
            ->withProperties([
                'action_id' => $actionId,
                'status_id' => $status->value,
                'location_id' => $locationId,
                'lessee_id' => $lesseeId,
                'remarks' => $remarks,
            ])
            ->log($actionId === 'vtin' ? 'Trip in verified (marked as Available)' : "Trip in rejected (back to {$status->label()})");
    }
}
