<?php

namespace App\Console\Commands;

use App\Enums\LifecycleStatus;
use App\Models\AssetMovement;
use App\Models\AssetType;
use App\Models\Equipment;
use App\Services\Lifecycle\TripInService;
use App\Services\Lifecycle\TripOutService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * One-time catch-up for Trip Out / Trip In: equipment that timed out or in before those statuses existed is put in
 * them now, so the asset team can verify it.
 *  - Available equipment whose latest trip is still out (timed out, not back) goes to Trip Out;
 *  - Deployed equipment whose latest trip came back after its deployment goes to Trip In, at the yard it came to.
 *  - a service vehicle (no status change) whose latest trip came back to a yard gets that yard as its location.
 * Preview by default.
 */
class TripStatusCatchUp extends Command
{
    protected $signature = 'assets:trip-status-catch-up
        {--execute : Really make the changes; without it the command only shows what it would do}
        {--force : Skip the confirmation question (with --execute)}
        {--since= : Only trips that timed out / in on or after this date (YYYY-MM-DD); older ones are left as they are}';

    protected $description = 'Put equipment that already timed out (Available) or in (Deployed) in Trip Out / Trip In, waiting for verification';

    public function handle(TripOutService $tripOut, TripInService $tripIn): int
    {
        $since = $this->option('since') ? Carbon::parse((string) $this->option('since'))->startOfDay() : null;

        $units = Equipment::query()
            ->where('asset_type_id', AssetType::equipmentId())
            ->whereIn('lifecycle_status_id', [LifecycleStatus::Idle->value, LifecycleStatus::Deployed->value])
            ->orderBy('eqm_prc_code')
            ->get();

        $toTripOut = $units
            ->where('lifecycle_status_id', LifecycleStatus::Idle->value)
            ->map(fn (Equipment $unit): ?AssetMovement => $tripOut->tripFor($unit))
            ->filter(fn (?AssetMovement $trip): bool => $trip !== null && ($since === null || $trip->time_out->gte($since)) && $tripOut->wouldMarkOnLeave($trip))
            ->values();

        $toTripIn = $units
            ->where('lifecycle_status_id', LifecycleStatus::Deployed->value)
            ->map(fn (Equipment $unit): ?AssetMovement => $tripIn->tripFor($unit))
            ->filter(fn (?AssetMovement $trip): bool => $trip !== null && ($since === null || $trip->time_in->gte($since)) && $tripIn->wouldMarkOnReturn($trip))
            ->values();

        $toPlace = Equipment::query()
            ->where('asset_type_id', AssetType::serviceVehicleId())
            ->orderBy('eqm_prc_code')
            ->get()
            ->map(fn (Equipment $vehicle): ?AssetMovement => $tripIn->tripFor($vehicle))
            ->filter(fn (?AssetMovement $trip): bool => $trip !== null && ($since === null || $trip->time_in->gte($since)) && $tripIn->wouldPlaceServiceVehicleOnReturn($trip))
            ->values();

        if ($toTripOut->isEmpty() && $toTripIn->isEmpty() && $toPlace->isEmpty()) {
            $this->info('No equipment has timed out or in since its last status change. Nothing to do.');

            return self::SUCCESS;
        }

        $this->table(['To', 'Unit', 'Name', 'Trip', 'When', 'Yard'], [
            ...$this->rows('Trip Out', $toTripOut, out: true),
            ...$this->rows('Trip In', $toTripIn, out: false),
            ...$this->rows('Set location', $toPlace, out: false),
        ]);

        if (! $this->option('execute')) {
            $this->info("{$toTripOut->count()} unit(s) would go to Trip Out and {$toTripIn->count()} to Trip In, and {$toPlace->count()} service vehicle(s) would get their yard as location. Run again with --execute to do it.");

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Change the status of these units?')) {
            return self::SUCCESS;
        }

        $out = $toTripOut->filter(fn (AssetMovement $trip): bool => $tripOut->markOnLeave($trip))->count();
        $in = $toTripIn->filter(fn (AssetMovement $trip): bool => $tripIn->markOnReturn($trip))->count();

        $placed = $toPlace->filter(fn (AssetMovement $trip): bool => $tripIn->placeServiceVehicleOnReturn($trip))->count();

        $this->info("{$out} unit(s) put in Trip Out and {$in} in Trip In, and {$placed} service vehicle(s) got their location. They are under Equipment Movements → For verification.");

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, AssetMovement>  $trips
     * @return list<array<int, mixed>>
     */
    private function rows(string $to, Collection $trips, bool $out): array
    {
        return $trips->each(fn (AssetMovement $trip) => $trip->loadMissing(['asset', 'yardOut', 'yardIn']))->map(fn (AssetMovement $trip): array => [
            $to,
            $trip->asset?->eqm_prc_code,
            $trip->asset?->eqm_name,
            $trip->getKey(),
            ($out ? $trip->time_out : $trip->time_in)?->format('M d, Y h:i A'),
            ($out ? $trip->yardOut : $trip->yardIn)?->name,
        ])->all();
    }
}
