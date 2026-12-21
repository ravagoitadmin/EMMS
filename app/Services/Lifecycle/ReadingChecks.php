<?php

namespace App\Services\Lifecycle;

use App\Enums\LifecycleStatus;
use App\Models\AppUser;
use App\Models\AssetMovement;
use App\Models\Equipment;
use App\Models\LifecycleLog;
use Carbon\CarbonInterface;
use DomainException;

/**
 * Every equipment "Out" and "In" reading is checked on its own. This holds what Trip Out and Trip In share: which
 * reading may be checked, writing the check on the trip, and the status a unit goes back to when its newest reading
 * is rejected.
 */
class ReadingChecks
{
    /**
     * Whether a reading may still move its unit: an equipment unit still in service, with no decision about it (a
     * lifecycle log) or other reading at or after the reading's time, so an old or late record cannot undo a change
     * made since.
     */
    public function canMove(Equipment $asset, AssetMovement $movement, CarbonInterface $at, LifecycleStatus $to): bool
    {
        if (! $asset->isEquipmentAsset() || in_array($asset->lifecycle(), [LifecycleStatus::Retired, LifecycleStatus::Disposed, LifecycleStatus::Allocated, $to], true)) {
            return false;
        }

        $changedAt = LifecycleLog::query()->where('asset_id', $asset->getKey())->max('logged_at');

        if ($changedAt !== null && $at->lessThanOrEqualTo($changedAt)) {
            return false;
        }

        return ! AssetMovement::query()
            ->where('asset_id', $asset->getKey())
            ->whereKeyNot($movement->getKey())
            ->whereNull('disregarded_at')
            ->where(fn ($later) => $later->where('time_out', '>', $at)->orWhere('time_in', '>', $at))
            ->exists();
    }

    /**
     * Whether someone already verified or rejected this reading (read fresh: a scanner may hold an old copy).
     *
     * @param  'out'|'in'  $side
     */
    public function isChecked(AssetMovement $movement, string $side): bool
    {
        return in_array(
            AssetMovement::query()->whereKey($movement->getKey())->value("{$side}_check"),
            [AssetMovement::CHECK_VERIFIED, AssetMovement::CHECK_REJECTED],
            true,
        );
    }

    /**
     * The reading being checked, and whether it is the one the unit's status comes from. Only that one changes the
     * unit; any other must still be waiting, and checking it only completes its record.
     *
     * @param  'out'|'in'  $side
     * @return array{0: ?AssetMovement, 1: bool}
     *
     * @throws DomainException
     */
    public function reading(Equipment $asset, ?AssetMovement $trip, ?AssetMovement $latest, string $side, LifecycleStatus $waiting): array
    {
        $trip = $trip === null ? $latest : AssetMovement::query()->lockForUpdate()->find($trip->getKey());
        $current = $this->isCurrent($asset, $trip, $latest, $waiting);

        if (! $current && ($trip === null || (int) $trip->asset_id !== (int) $asset->getKey() || $trip->disregarded_at !== null || $trip->{"{$side}_check"} !== AssetMovement::CHECK_WAITING)) {
            throw new DomainException('This unit is no longer waiting for '.strtolower($waiting->label()).' verification.');
        }

        return [$trip, $current];
    }

    public function isCurrent(Equipment $asset, ?AssetMovement $trip, ?AssetMovement $latest, LifecycleStatus $waiting): bool
    {
        return $asset->lifecycle() === $waiting
            && ($trip === null || (int) $trip->getKey() === (int) $latest?->getKey());
    }

    /**
     * @param  'out'|'in'  $side
     */
    public function record(?AssetMovement $trip, string $side, bool $verified, string $remarks, AppUser $by): void
    {
        $trip?->update([
            "{$side}_check" => $verified ? AssetMovement::CHECK_VERIFIED : AssetMovement::CHECK_REJECTED,
            "{$side}_checked_by" => $by->getKey(),
            "{$side}_checked_at" => now(),
            "{$side}_check_remarks" => $remarks,
        ]);
    }

    /**
     * What a unit goes back to when its newest reading is rejected: the last status a person confirmed, never Trip
     * Out or Trip In. A status set without a history entry is kept on the first reading made after it.
     *
     * @return array{status: LifecycleStatus, location_id: ?int, lessee_id: ?int}
     */
    public function statusBefore(Equipment $asset, LifecycleStatus $waiting): array
    {
        $readings = [LifecycleStatus::TripOut->value, LifecycleStatus::TripIn->value];
        $logs = fn () => LifecycleLog::query()->where('asset_id', $asset->getKey());

        $confirmed = $logs()->whereNotIn('status_id', $readings)->latest('logged_at')->latest('id')->first();

        $firstReading = $logs()
            ->whereIn('status_id', $readings)
            ->when($confirmed, fn ($query) => $query->where(fn ($after) => $after
                ->where('logged_at', '>', $confirmed->logged_at)
                ->orWhere(fn ($same) => $same->where('logged_at', $confirmed->logged_at)->where('id', '>', $confirmed->id))))
            ->oldest('logged_at')
            ->oldest('id')
            ->first();

        // With no history at all: a unit first read coming in was out, one first read leaving was in the yard.
        $status = $this->settled($firstReading?->previous_status_id)
            ?? $this->settled($confirmed?->status_id)
            ?? (($firstReading?->status_id ?? $waiting->value) === LifecycleStatus::TripIn->value ? LifecycleStatus::Deployed : LifecycleStatus::Idle);

        if ($status !== LifecycleStatus::Deployed) {
            return ['status' => $status, 'location_id' => $asset->location_id, 'lessee_id' => null];
        }

        $deployment = $logs()->deployments()->latest('logged_at')->latest('id')->first();

        return [
            'status' => $status,
            'location_id' => $deployment?->deploy_to_loc_id ?? $asset->location_id,
            'lessee_id' => $deployment?->lessee_id,
        ];
    }

    private function settled(?string $statusId): ?LifecycleStatus
    {
        $status = LifecycleStatus::tryFrom((string) $statusId);

        return in_array($status, [LifecycleStatus::TripOut, LifecycleStatus::TripIn], true) ? null : $status;
    }
}
