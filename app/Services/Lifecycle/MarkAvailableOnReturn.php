<?php

namespace App\Services\Lifecycle;

use App\Enums\LifecycleStatus;
use App\Models\Action;
use App\Models\AssetMovement;
use App\Models\Equipment;
use App\Models\LifecycleLog;
use Illuminate\Support\Facades\DB;

/**
 * A deployed equipment unit (not a service vehicle or accessory) that times in is back in a yard (the scanner is at
 * Valenzuela; a time in typed by hand can be any yard): it becomes Available, at that yard, with the
 * change logged as made by "System".
 *
 * It only touches a Deployed unit, and only when the time in is later than its latest deployment, so an old or
 * late record (an import, a scan entered afterwards) cannot undo a deployment made since. Maintenance, Retired and
 * Disposed units stay as they are, and so does every other yard.
 */
class MarkAvailableOnReturn
{
    public const PERFORMER_NAME = 'System';

    /**
     * @return bool whether the unit was changed
     */
    public function handle(AssetMovement $movement): bool
    {
        $onlyYards = config('asset_movements.available_yard_ids', []);

        if ($movement->time_in === null || $movement->yard_in_id === null || $movement->disregarded_at !== null || ($onlyYards !== [] && ! in_array($movement->yard_in_id, $onlyYards, true))) {
            return false;
        }

        return DB::transaction(function () use ($movement): bool {
            $asset = Equipment::query()->lockForUpdate()->find($movement->asset_id);

            if ($asset === null || ! $asset->isEquipmentAsset() || $asset->lifecycle_status_id !== LifecycleStatus::Deployed->value) {
                return false;
            }

            $deployedAt = LifecycleLog::query()
                ->where('asset_id', $asset->getKey())
                ->where('status_id', LifecycleStatus::Deployed->value)
                ->max('logged_at');

            if ($deployedAt !== null && $movement->time_in->lessThanOrEqualTo($deployedAt)) {
                return false;
            }

            $action = Action::query()->where('a_id', LifecycleStatus::Idle->actionId())->first();

            $asset->update([
                'lifecycle_status_id' => LifecycleStatus::Idle->value,
                'location_id' => $movement->yard_in_id,
            ]);

            $asset->lifecycleLogs()->create([
                'asset_id' => $asset->getKey(),
                'action_id' => LifecycleStatus::Idle->actionId(),
                'status_id' => LifecycleStatus::Idle->value,
                'deploy_to_loc_id' => $movement->yard_in_id,
                'remarks' => 'Timed in at the yard on '.$movement->time_in->format('M d, Y h:i A').'.',
                'performed_by' => null,
                'performed_by_name' => self::PERFORMER_NAME,
                'logged_at' => now(),
            ]);

            activity()
                ->performedOn($asset)
                ->withProperties([
                    'action_id' => LifecycleStatus::Idle->actionId(),
                    'status_id' => LifecycleStatus::Idle->value,
                    'location_id' => $movement->yard_in_id,
                    'asset_movement_id' => $movement->getKey(),
                ])
                ->log('Marked as '.($action?->a_present_tense ?? 'Available').' (timed in at the yard)');

            return true;
        });
    }
}
