<?php

namespace App\Console\Commands;

use App\Enums\LifecycleStatus;
use App\Models\Equipment;
use App\Models\LifecycleLog;
use App\Models\Location;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One-time cleanup of "locations" that were used as statuses before Retired and Disposed existed:
 * assets at SOLD are disposed, disposed assets lose their location, assets at FOR VERIFICATION are listed for a
 * person to check, and those locations are deleted once nothing uses them. Preview by default.
 */
class CleanStatusLocations extends Command
{
    protected $signature = 'assets:clean-status-locations
        {--execute : Really make the changes; without it the command only shows what it would do}
        {--force : Skip the confirmation question (with --execute)}';

    protected $description = 'Dispose the assets at the SOLD location, clear the location of disposed assets and delete the SOLD / NOT EXISTING / FOR VERIFICATION locations once they are empty';

    public const SOLD = 'SOLD';

    /** @var list<string> location names that are really a status */
    public const STATUS_LOCATIONS = ['SOLD', 'NOT EXISTING', 'FOR VERIFICATION'];

    public function handle(): int
    {
        $locations = Location::query()->get()
            ->filter(fn (Location $location): bool => in_array($this->normalize($location->name), self::STATUS_LOCATIONS, true))
            ->values();
        $soldIds = $locations->filter(fn (Location $location): bool => $this->normalize($location->name) === self::SOLD)->modelKeys();

        $atSold = Equipment::query()->with('assetType')->withCount('accessories')
            ->whereIn('location_id', $soldIds === [] ? [0] : $soldIds)
            ->where(fn ($query) => $query->whereNull('lifecycle_status_id')->orWhere('lifecycle_status_id', '!=', LifecycleStatus::Disposed->value))
            ->orderBy('eqm_prc_code')
            ->get();
        [$withAccessories, $toDispose] = $atSold->partition(fn (Equipment $asset): bool => $asset->accessories_count > 0);

        $disposedWithLocation = Equipment::query()
            ->where('lifecycle_status_id', LifecycleStatus::Disposed->value)
            ->whereNotNull('location_id')
            ->whereNotIn('eqm_id', $toDispose->modelKeys() ?: [0])
            ->get();

        $toVerify = Equipment::query()->with('lifecycleStatus')
            ->whereIn('location_id', $locations->filter(fn (Location $location): bool => $this->normalize($location->name) === 'FOR VERIFICATION')->modelKeys() ?: [0])
            ->orderBy('eqm_prc_code')
            ->get();

        $this->table(['Result', 'Count'], [
            ['Status-like locations found ('.implode(' / ', self::STATUS_LOCATIONS).')', $locations->count()],
            ['Assets at SOLD to dispose', $toDispose->count()],
            ['Assets at SOLD skipped (accessories still allocated)', $withAccessories->count()],
            ['Disposed assets whose location will be cleared', $disposedWithLocation->count()],
            ['Assets at FOR VERIFICATION (to check by hand)', $toVerify->count()],
        ]);

        $this->listAssets('To dispose (location SOLD)', $toDispose);
        $this->listAssets('Skipped: unallocate their accessories first, then dispose them on the asset page', $withAccessories);
        $this->listAssets('To check by hand, then Set to Available / Deploy with the real location, or Retire / Dispose', $toVerify);

        if (! $this->option('execute')) {
            $this->info('Preview only. Nothing was changed. Run again with --execute to make the changes.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Dispose '.$toDispose->count().' asset(s), clear '.$disposedWithLocation->count().' location(s) and delete the empty status locations?', false)) {
            $this->warn('Cancelled. Nothing was changed.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($toDispose, $disposedWithLocation): void {
            foreach ($toDispose as $asset) {
                $soldLocationId = $asset->location_id;

                $asset->update([
                    'lifecycle_status_id' => LifecycleStatus::Disposed->value,
                    'location_id' => null,
                    'parent_id' => null,
                ]);

                LifecycleLog::create([
                    'asset_id' => $asset->eqm_id,
                    'action_id' => LifecycleStatus::Disposed->actionId(),
                    'status_id' => LifecycleStatus::Disposed->value,
                    'deploy_to_loc_id' => $soldLocationId,
                    'remarks' => 'Its location was "SOLD" (cleanup of status locations).',
                    'logged_at' => now(),
                ]);
            }

            foreach ($disposedWithLocation as $asset) {
                $asset->update(['location_id' => null]);
            }
        });

        [$deleted, $kept] = $this->deleteEmptyLocations($locations);

        $message = "Disposed {$toDispose->count()} asset(s) at SOLD, cleared the location of {$disposedWithLocation->count()} disposed asset(s) and deleted ".count($deleted).' status location(s)';

        activity()
            ->event('updated')
            ->withProperties([
                'disposed' => $toDispose->pluck('eqm_prc_code')->all(),
                'locations_cleared' => $disposedWithLocation->pluck('eqm_prc_code')->all(),
                'locations_deleted' => $deleted,
                'locations_kept' => $kept,
            ])
            ->log($message);

        $this->info($message.'.');

        foreach ($kept as $name => $reason) {
            $this->warn("Kept \"{$name}\": {$reason}");
        }

        return self::SUCCESS;
    }

    /**
     * Deletes the status locations nothing uses any more (no assets, no child locations, no RFID history).
     *
     * @param  Collection<int, Location>  $locations
     * @return array{0: list<string>, 1: array<string, string>} deleted names, kept name => reason
     */
    private function deleteEmptyLocations(Collection $locations): array
    {
        $deleted = [];
        $kept = [];

        foreach ($locations as $location) {
            $location->refresh();
            $label = "{$location->name} (#{$location->getKey()})";
            $reason = $location->deletionBlockedReason();

            if ($reason !== null) {
                $kept[$label] = $reason;

                continue;
            }

            try {
                $location->delete();
                $deleted[] = $label;
            } catch (Throwable $exception) {
                // For example an equipment trip that used it as a yard.
                $kept[$label] = 'it is still used elsewhere ('.class_basename($exception).').';
            }
        }

        return [$deleted, $kept];
    }

    /**
     * @param  Collection<int, Equipment>  $assets
     */
    private function listAssets(string $title, Collection $assets): void
    {
        if ($assets->isEmpty()) {
            return;
        }

        $this->line($title.':');
        $this->table(['Asset code', 'Name', 'Status'], $assets->map(fn (Equipment $asset): array => [
            $asset->eqm_prc_code,
            $asset->eqm_name,
            $asset->lifecycleStatus?->status_title ?? $asset->lifecycle_status_id ?? '—',
        ])->all());
    }

    private function normalize(?string $name): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) $name)));
    }
}
