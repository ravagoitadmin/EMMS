<?php

namespace App\Filament\Concerns;

use App\Filament\Support\WorkOrderFields;
use App\Models\AppUser;
use App\Models\WorkOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * How the work order resources answer the global search: by number, equipment (code or name), technician and what was
 * written about the problem, newest first. Each resource adds what else its readers may see.
 */
trait SearchesWorkOrdersGlobally
{
    /**
     * @return array<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return [
            'wo_no',
            'wo_title',
            'wo_req_desc',
            'wo_desc',
            'equipment.eqm_prc_code',
            'equipment.eqm_name',
        ];
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return static::getEloquentQuery()->latest('wo_id');
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        /** @var WorkOrder $record */
        return $record->activityLabel();
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var WorkOrder $record */
        return array_filter([
            'Equipment' => $record->equipment?->assetCodeAndName(),
            'Status' => $record->status ? WorkOrderFields::statusLabel($record, $record->status->status_title) : null,
            'Date Requested' => $record->wo_requested_dt?->format('M d, Y'),
            'Technicians' => $record->relationLoaded('workers')
                ? $record->workers->map(fn (AppUser $worker): string => "{$worker->user_fname} {$worker->user_lname}")->implode(', ')
                : null,
        ]);
    }
}
