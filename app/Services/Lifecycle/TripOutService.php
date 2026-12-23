<?php

namespace App\Services\Lifecycle;

use App\Enums\LifecycleStatus;
use App\Models\AppUser;
use App\Models\AssetMovement;
use App\Models\Equipment;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * "Trip Out": an equipment unit (not a service vehicle or accessory) whose newest reading is a time out waits in Trip
 * Out until the asset team verifies why it left:
 *  - a deployment: it becomes Deployed at the site, with the lessee;
 *  - a yard transfer (for parking): it becomes Available at the other yard;
 *  - transit (passing through, with no assigned work): it becomes Available and stays of its yard;
 * or rejects it (a wrong scan): it goes back to the last status a person confirmed.
 *
 * Only the newest reading moves the unit (see ReadingChecks). An older time out still waiting can be verified or
 * rejected too; that only completes its record.
 */
class TripOutService
{
    public const PERFORMER_NAME = 'System';

    public const DEPLOYMENT = 'deployment';

    public const YARD_TRANSFER = 'yard_transfer';

    public const TRANSIT = 'transit';

    public function __construct(private readonly ReadingChecks $checks) {}

    /**
     * @return array<string, string>
     */
    public static function purposes(): array
    {
        return [
            self::DEPLOYMENT => 'Deployment',
            self::YARD_TRANSFER => 'Yard transfer (for parking)',
            self::TRANSIT => 'Transit / Passing through',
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

            $previous = $asset->lifecycle_status_id;

            $asset->update(['lifecycle_status_id' => LifecycleStatus::TripOut->value]);

            // Logged at the time out itself, so a time in that comes with it (a batch of scans) is still later.
            $asset->lifecycleLogs()->create([
                'asset_id' => $asset->getKey(),
                'action_id' => LifecycleStatus::TripOut->actionId(),
                'status_id' => LifecycleStatus::TripOut->value,
                'previous_status_id' => $previous,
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

            $movement->markWaiting('out');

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
     * Whether this time out is the one the unit's Trip Out status comes from, so checking it changes the unit.
     */
    public function isCurrent(Equipment $asset, ?AssetMovement $trip): bool
    {
        return $this->checks->isCurrent($asset, $trip, $this->tripFor($asset), LifecycleStatus::TripOut);
    }

    /**
     * Records why the unit left. For its newest reading the unit becomes Deployed or Available; for an older one only
     * the history is completed, dated when it left. `location_id` is where it went: its new site or yard, or for
     * transit the place it passed by, which does not become its location.
     *
     * @param  array{purpose: string, location_id: int|string, lessee_id?: int|string|null, remarks: string}  $data
     * @param  AssetMovement|null  $trip  the reading to verify; the unit's latest time out when not given
     *
     * @throws DomainException
     */
    public function verify(Equipment $asset, array $data, AppUser $by, ?AssetMovement $trip = null): void
    {
        $purpose = (string) ($data['purpose'] ?? '');

        if (! array_key_exists($purpose, self::purposes())) {
            throw new DomainException('Choose why it left: a deployment, a yard transfer or transit.');
        }

        $deployment = $purpose === self::DEPLOYMENT;

        if (empty($data['location_id']) || ($deployment && empty($data['lessee_id']))) {
            throw new DomainException(match ($purpose) {
                self::DEPLOYMENT => 'Choose where it was deployed to and the lessee.',
                self::YARD_TRANSFER => 'Choose the yard it was transferred to.',
                default => 'Choose where it went.',
            });
        }

        DB::transaction(function () use ($asset, $data, $by, $purpose, $deployment, $trip): void {
            $locked = Equipment::query()->lockForUpdate()->findOrFail($asset->getKey());
            [$reading, $current] = $this->checks->reading($locked, $trip, $this->tripFor($locked), 'out', LifecycleStatus::TripOut);

            $status = $deployment ? LifecycleStatus::Deployed : LifecycleStatus::Idle;
            $locationId = (int) $data['location_id'];
            // Marked as transit, so it can be told apart from a yard transfer in the history.
            $remarks = $purpose === self::TRANSIT ? "Transit: {$data['remarks']}" : (string) $data['remarks'];

            if ($current) {
                $locked->update([
                    'lifecycle_status_id' => $status->value,
                    ...($purpose === self::TRANSIT ? [] : ['location_id' => $locationId]),
                ]);
            }

            $this->checks->record($reading, 'out', true, $remarks, $by);

            $this->log($locked, 'vtout', $status, $locationId, $remarks, $by, $deployment ? (int) $data['lessee_id'] : null, $reading?->time_out, match ($purpose) {
                self::DEPLOYMENT => 'Trip out verified: deployed',
                self::YARD_TRANSFER => 'Trip out verified: yard transfer (marked as Available)',
                default => 'Trip out verified: transit (marked as Available)',
            });
        });
    }

    /**
     * The time out was wrong (the unit did not really leave). For its newest reading the unit goes back to the last
     * status a person confirmed; an older one is only marked.
     *
     * @return LifecycleStatus|null the status the unit went back to, or null when its status was not changed
     *
     * @throws DomainException
     */
    public function reject(Equipment $asset, string $reason, AppUser $by, ?AssetMovement $trip = null): ?LifecycleStatus
    {
        return DB::transaction(function () use ($asset, $reason, $by, $trip): ?LifecycleStatus {
            $locked = Equipment::query()->lockForUpdate()->findOrFail($asset->getKey());
            [$reading, $current] = $this->checks->reading($locked, $trip, $this->tripFor($locked), 'out', LifecycleStatus::TripOut);

            $this->checks->record($reading, 'out', false, $reason, $by);

            if (! $current) {
                activity()
                    ->performedOn($locked)
                    ->causedBy($by)
                    ->withProperties(['asset_movement_id' => $reading?->getKey(), 'remarks' => $reason])
                    ->log('An older trip out was rejected (status not changed)');

                return null;
            }

            $before = $this->checks->statusBefore($locked, LifecycleStatus::TripOut);

            $locked->update([
                'lifecycle_status_id' => $before['status']->value,
                'location_id' => $before['location_id'],
            ]);

            $this->log($locked, 'rtout', $before['status'], $before['location_id'], $reason, $by, $before['lessee_id'],
                $reading?->time_out, "Trip out rejected (back to {$before['status']->label()})");

            return $before['status'];
        });
    }

    private function tripCanMarkLeave(AssetMovement $movement): bool
    {
        return $movement->time_out !== null
            && $movement->time_in === null
            && $movement->disregarded_at === null
            && ! $this->checks->isChecked($movement, 'out');
    }

    private function unitCanBeMarkedBy(Equipment $asset, AssetMovement $movement): bool
    {
        return $this->checks->canMove($asset, $movement, $movement->time_out, LifecycleStatus::TripOut);
    }

    /**
     * A check is dated at the reading it is about, not when it was clicked, so the history stays in the order things
     * happened.
     */
    private function log(Equipment $asset, string $actionId, LifecycleStatus $status, ?int $locationId, string $remarks, AppUser $by, ?int $lesseeId, ?CarbonInterface $at, string $activity): void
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
            ->log($activity);
    }
}
