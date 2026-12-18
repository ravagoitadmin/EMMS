<?php

namespace App\Services\Lifecycle;

use App\Enums\LifecycleStatus;
use App\Models\AppUser;
use App\Models\ArrivalReport;
use App\Models\AssetMovement;
use App\Models\Equipment;
use App\Models\LifecycleLog;
use App\Services\ArrivalReports\ArrivalReportService;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * "Trip In": a deployed equipment unit (not a service vehicle or accessory) that times in is back in a yard (the
 * scanner is at Valenzuela; a time in typed by hand can be any yard). It waits in Trip In, at that yard, until the
 * asset team verifies it (it becomes Available, optionally with the operator's arrival report) or rejects it (a
 * wrong scan: it goes back to what it was before, Deployed at its last site or Available in the yard).
 *
 * Only a Deployed unit is moved to Trip In, and only when the time in is later than its latest deployment, so an
 * old or late record (an import, a scan entered afterwards) cannot undo a deployment made since.
 */
class TripInService
{
    public const PERFORMER_NAME = 'System';

    public function __construct(private readonly ArrivalReportService $arrivalReports) {}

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

            $asset->update([
                'lifecycle_status_id' => LifecycleStatus::TripIn->value,
                'location_id' => $movement->yard_in_id,
            ]);

            $asset->lifecycleLogs()->create([
                'asset_id' => $asset->getKey(),
                'action_id' => LifecycleStatus::TripIn->actionId(),
                'status_id' => LifecycleStatus::TripIn->value,
                'deploy_to_loc_id' => $movement->yard_in_id,
                'remarks' => 'Timed in at the yard on '.$movement->time_in->format('M d, Y h:i A').($movement->isManualIn() ? ' (entered by hand).' : ' (RFID scan).'),
                'performed_by' => null,
                'performed_by_name' => self::PERFORMER_NAME,
                'logged_at' => now(),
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
            && ($onlyYards === [] || in_array($movement->yard_in_id, $onlyYards, true));
    }

    /**
     * A Deployed equipment unit, whose latest deployment is older than the time in, and that has not gone out again
     * since (a late time in typed for an old trip must not bring back a unit that is out).
     */
    private function unitCanBeMarkedBy(Equipment $asset, AssetMovement $movement): bool
    {
        // Deployed, or Trip Out (it left and came back before anyone verified why it left).
        if (! $asset->isEquipmentAsset() || ! in_array($asset->lifecycle(), [LifecycleStatus::Deployed, LifecycleStatus::TripOut], true)) {
            return false;
        }

        $deployedAt = LifecycleLog::query()
            ->where('asset_id', $asset->getKey())
            ->whereIn('status_id', [LifecycleStatus::Deployed->value, LifecycleStatus::TripOut->value])
            ->max('logged_at');

        if ($deployedAt !== null && $movement->time_in->lessThanOrEqualTo($deployedAt)) {
            return false;
        }

        return ! AssetMovement::query()
            ->where('asset_id', $asset->getKey())
            ->whereKeyNot($movement->getKey())
            ->whereNull('disregarded_at')
            ->where('time_out', '>', $movement->time_in)
            ->exists();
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
     * The unit becomes Available where it timed in. With $arrivalReport, the operator's arrival report is created in
     * the same step (all or nothing).
     *
     * @param  array<string, mixed>|null  $arrivalReport
     *
     * @throws DomainException
     */
    public function verify(Equipment $asset, string $remarks, AppUser $by, ?array $arrivalReport = null): ?ArrivalReport
    {
        return DB::transaction(function () use ($asset, $remarks, $by, $arrivalReport): ?ArrivalReport {
            $locked = $this->lockTripIn($asset);

            $locked->update(['lifecycle_status_id' => LifecycleStatus::Idle->value]);

            $this->log($locked, 'vtin', LifecycleStatus::Idle, $locked->location_id, $remarks, $by);

            return $arrivalReport === null
                ? null
                : $this->arrivalReports->create(['asset_id' => $locked->getKey()] + $arrivalReport, $by);
        });
    }

    /**
     * The time in was wrong: the unit goes back to what it was before the gate read it, never to Trip Out (nobody
     * confirmed it left). A unit that was Deployed is Deployed again, at the site and with the lessee of its latest
     * deployment; a unit the gate first read leaving the yard was in the yard, so it is Available where it was read.
     *
     * @return LifecycleStatus the status the unit went back to
     *
     * @throws DomainException
     */
    public function reject(Equipment $asset, string $reason, AppUser $by): LifecycleStatus
    {
        return DB::transaction(function () use ($asset, $reason, $by): LifecycleStatus {
            $locked = $this->lockTripIn($asset);

            if ($this->wasInTheYard($locked)) {
                $locked->update(['lifecycle_status_id' => LifecycleStatus::Idle->value]);
                $this->log($locked, 'rtin', LifecycleStatus::Idle, $locked->location_id, $reason, $by);

                return LifecycleStatus::Idle;
            }

            $deployment = LifecycleLog::query()
                ->where('asset_id', $locked->getKey())
                ->deployments()
                ->latest('logged_at')
                ->latest('id')
                ->first();

            $locationId = $deployment?->deploy_to_loc_id ?? $locked->location_id;

            $locked->update([
                'lifecycle_status_id' => LifecycleStatus::Deployed->value,
                'location_id' => $locationId,
            ]);

            $this->log($locked, 'rtin', LifecycleStatus::Deployed, $locationId, $reason, $by, $deployment?->lessee_id);

            return LifecycleStatus::Deployed;
        });
    }

    /**
     * Whether the first gate reading since the last status a person confirmed was a time out: only a unit in the yard
     * goes to Trip Out. A time in first means it was out.
     */
    private function wasInTheYard(Equipment $asset): bool
    {
        $readings = [LifecycleStatus::TripOut->value, LifecycleStatus::TripIn->value];
        $logs = fn () => LifecycleLog::query()->where('asset_id', $asset->getKey());

        $confirmedId = $logs()->whereNotIn('status_id', $readings)->max('id');

        $firstReading = $logs()
            ->when($confirmedId, fn ($query, $id) => $query->where('id', '>', $id))
            ->whereIn('status_id', $readings)
            ->oldest('id')
            ->value('status_id');

        return $firstReading === LifecycleStatus::TripOut->value;
    }

    private function lockTripIn(Equipment $asset): Equipment
    {
        $locked = Equipment::query()->lockForUpdate()->findOrFail($asset->getKey());

        if ($locked->lifecycle() !== LifecycleStatus::TripIn) {
            throw new DomainException('This unit is no longer waiting for trip in verification.');
        }

        return $locked;
    }

    private function log(Equipment $asset, string $actionId, LifecycleStatus $status, ?int $locationId, string $remarks, AppUser $by, ?int $lesseeId = null): void
    {
        $asset->lifecycleLogs()->create([
            'asset_id' => $asset->getKey(),
            'action_id' => $actionId,
            'status_id' => $status->value,
            'deploy_to_loc_id' => $locationId,
            'lessee_id' => $lesseeId,
            'remarks' => $remarks,
            'performed_by' => $by->getKey(),
            'logged_at' => now(),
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
