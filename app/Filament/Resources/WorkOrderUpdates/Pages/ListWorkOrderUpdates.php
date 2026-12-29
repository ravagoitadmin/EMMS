<?php

namespace App\Filament\Resources\WorkOrderUpdates\Pages;

use App\Filament\Resources\WorkOrderUpdates\WorkOrderUpdateResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListWorkOrderUpdates extends ListRecords
{
    protected static string $resource = WorkOrderUpdateResource::class;

    /** The tabs group the updates by the status their work order is in now. */
    private const STATUS_TABS = [
        'new' => ['New Request', ['pnd', 'pndwor']],
        'in_progress' => ['In Progress', ['inprog', 'rca']],
        'for_approval' => ['Pending Completion Approval', ['pca']],
        'completed' => ['Completed', ['cmp']],
        'rejected' => ['Rejected', ['rej']],
        'cancelled' => ['Cancelled', ['cnc']],
    ];

    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make('All')->badge(fn (): int => WorkOrderUpdateResource::getEloquentQuery()->count())];

        foreach (self::STATUS_TABS as $key => [$label, $statuses]) {
            $inStatus = fn (Builder $query): Builder => $query->whereHas('workOrder', fn (Builder $workOrder) => $workOrder->whereIn('wo_status_id', $statuses));

            $tabs[$key] = Tab::make($label)
                ->badge(fn (): int => $inStatus(WorkOrderUpdateResource::getEloquentQuery())->count())
                ->modifyQueryUsing($inStatus);
        }

        return $tabs;
    }
}
