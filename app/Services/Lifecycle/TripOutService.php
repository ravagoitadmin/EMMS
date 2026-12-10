<?php

namespace App\Services\Lifecycle;

use App\Enums\LifecycleStatus;
use App\Models\AppUser;
use App\Models\AssetMovement;
use App\Models\Equipment;
use App\Models\LifecycleLog;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * "Trip Out": an equipment unit (not a service vehicle or accessory) that was in the yard (Available, or Trip In not
 * yet verified) and times out waits in Trip Out until the asset team verifies why it left:
 *  - a deployment: it becomes Deployed at the site, with the lessee;
 *  - a yard transfer (for parking): it becomes Available at the other yard;
 * or rejects it (a wrong scan): it goes back to the status it had before.
 *
 * Only the latest trip counts, and only when its time out is later than the unit's last lifecycle change, so an old
 * or late record (an import, a trip typed afterwards) cannot undo a change made since.
 */
class TripOutService
{
    public const PERFORMER_NAME = 'System';

    public const DEPLOYMENT = 'deployment';

    public const YARD_TRANSFER = 'yard_transfer';

    /**
     * @return array<string, string>
     */
    public static function purposes(): array
    {
        return [
            self::DEPLOYMENT => 'Deployment',
            self::YARD_TRANSFER => 'Yard transfer (for parking)',
        ];
    }

    /**
     * @return bool whether the unit was moved to Trip Out
     */
    public function markOnLeave(AssetMovement $movement): bool
    {
        if (! $this->tripCanMarkLeave($movement)) {
            return false;
        }

        return DB::transaction(function () use ($movement): bool {
            $asset = Equipment::query()->lockForUpdate()->find($movement->asset_id);

            if ($asset === null || ! $this->unitCanBeMarkedBy($asset, $movement)) {
                return false;
            }

            $asset->update(['lifecycle_status_id' => LifecycleStatus::TripOut->value]);

            // Logged at the time out itself, so a time in that comes with it (a batch of scans) is still later.
            $asset->lifecycleLogs()->create([
                'asset_id' => $asset->getKey(),
                'action_id' => LifecycleStatus::TripOut->actionId(),
                'status_id' => LifecycleStatus::TripOut->value,
                'deploy_to_loc_id' => $movement->yard_out_id,
                'remarks' => 'Timed out of the yard on '.$movement->time_out->format('M d, Y h:i A').($movement->isManualOut() ? ' (entered by hand).' : ' (RFID scan).'),
                'performed_by' => null,
                'performed_by_name' => self::PERFORMER_NAME,
                'logged_at' => $movement->time_out,
            ]);

            activity()
                ->performedOn($asset)
                ->withProperties([
                    'action_id' => LifecycleStatus::TripOut->actionId(),
                    'status_id' => LifecycleStatus::TripOut->value,
                    'asset_movement_id' => $movement->getKey(),
                ])
                ->log('Marked as Trip Out (timed out of the yard)');

            return true;
        });
    }

    /**
     * Whether this time out would put its unit in Trip Out now (used to preview the catch-up of older time outs).
     */
    public function wouldMarkOnLeave(AssetMovement $movement): bool
    {
        $asset = Equipment::query()->find($movement->asset_id);

        return $asset !== null && $this->tripCanMarkLeave($movement) && $this->unitCanBeMarkedBy($asset, $movement);
    }

    /**
     * The trip that took the unit out: its latest time out that was not disregarded.
     */
    public function tripFor(Equipment $asset): ?AssetMovement
    {
        return AssetMovement::query()
            ->where('asset_id', $asset->getKey())
            ->whereNotNull('time_out')
            ->whereNull('disregarded_at')
            ->latest('time_out')
            ->latest('id')
            ->first();
    }

    /**
     * @param  array{purpose: string, location_id: int|string, lessee_id?: int|string|null, remarks: string}  $data
     *
     * @throws DomainException
     */
    public function verify(Equipment $asset, array $data, AppUser $by): void
    {
        $deployment = ($data['purpose'] ?? null) === self::DEPLOYMENT;

        if (! $deployment && ($data['purpose'] ?? null) !== self::YARD_TRANSFER) {
            throw new DomainException('Choose whether it left for a deployment or a yard transfer.');
        }

        if (empty($data['location_id']) || ($deployment && empty($data['lessee_id']))) {
            throw new DomainException($deployment ? 'Choose where it was deployed to and the lessee.' : 'Choose the yard it was transferred to.');
        }

        DB::transaction(function () use ($asset, $data, $by, $deployment): void {
            $locked = $this->lockTripOut($asset);
            $status = $deployment ? LifecycleStatus::Deployed : LifecycleStatus::Idle;
            $locationId = (int) $data['location_id'];

            $locked->update([
                'lifecycle_status_id' => $status->value,
                'location_id' => $locationId,
            ]);

            $this->log($locked, 'vtout', $status, $locationId, (string) $data['remarks'], $by, $deployment ? (int) $data['lessee_id'] : null,
                $deployment ? 'Trip out verified: deployed' : 'Trip out verified: yard transfer (marked as Available)');
        });
    }

    /**
     * The time out was wrong (the unit did not really leave): it goes back to the status it had before.
     *
     * @throws DomainException
     */
    public function reject(Equipment $asset, string $reason, AppUser $by): void
    {
        DB::transaction(function () use ($asset, $reason, $by): void {
            $locked = $this->lockTripOut($asset);

            $tripOutLogId = LifecycleLog::query()
                ->where('asset_id', $locked->getKey())
                ->where('action_id', LifecycleStatus::TripOut->actionId())
                ->max('id');

            $before = LifecycleLog::query()
                ->where('asset_id', $locked->getKey())
                ->when($tripOutLogId, fn ($logs, $id) => $logs->where('id', '<', $id))
                ->latest('id')
                ->value('status_id');

            $status = LifecycleStatus::tryFrom((string) $before);
            $status = $status === null || $status === LifecycleStatus::TripOut ? LifecycleStatus::Idle : $status;

            $locked->update(['lifecycle_status_id' => $status->value]);

            $this->log($locked, 'rtout', $status, $locked->location_id, $reason, $by, null, "Trip out rejected (back to {$status->label()})");
        });
    }

    private function tripCanMarkLeave(AssetMovement $movement): bool
    {
        return $movement->time_out !== null
            && $movement->time_in === null
            && $movement->disregarded_at === null;
    }

    /**
     * An equipment unit in the yard (Available, or Trip In not yet verified), whose last lifecycle change is older
     * than the time out, and with no later trip.
     */
    private function unitCanBeMarkedBy(Equipment $asset, AssetMovement $movement): bool
    {
        if (! $asset->isEquipmentAsset() || ! in_array($asset->lifecycle(), [LifecycleStatus::Idle, LifecycleStatus::TripIn], true)) {
            return false;
        }

        $changedAt = LifecycleLog::query()->where('asset_id', $asset->getKey())->max('logged_at');

        if ($changedAt !== null && $movement->time_out->lessThanOrEqualTo($changedAt)) {
            return false;
        }

        return ! AssetMovement::query()
            ->where('asset_id', $asset->getKey())
            ->whereKeyNot($movement->getKey())
            ->whereNull('disregarded_at')
            ->where(fn ($later) => $later->where('time_out', '>', $movement->time_out)->orWhere('time_in', '>', $movement->time_out))
            ->exists();
    }

    private function lockTripOut(Equipment $asset): Equipment
    {
        $locked = Equipment::query()->lockForUpdate()->findOrFail($asset->getKey());

        if ($locked->lifecycle() !== LifecycleStatus::TripOut) {
            throw new DomainException('This unit is no longer waiting for trip out verification.');
        }

        return $locked;
    }

    private function log(Equipment $asset, string $actionId, LifecycleStatus $status, ?int $locationId, string $remarks, AppUser $by, ?int $lesseeId, string $activity): void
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
            ->log($activity);
    }
}
