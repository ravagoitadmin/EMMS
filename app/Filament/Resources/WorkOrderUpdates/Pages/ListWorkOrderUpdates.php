<?php

namespace App\Filament\Resources\WorkOrderUpdates\Pages;

use App\Filament\Resources\WorkOrderUpdates\WorkOrderUpdateResource;
use App\Filament\Support\WorkOrderFields;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

class ListWorkOrderUpdates extends ListRecords
{
    protected static string $resource = WorkOrderUpdateResource::class;

    /** The tabs group the updates by the status their work order is in now. */
    private const STATUS_TABS = [
        'new' => ['New Request', 'Naghihintay', ['pnd', 'pndwor']],
        'in_progress' => ['In Progress', 'Ginagawa Pa', ['inprog', 'rca']],
        'for_approval' => ['Pending Completion Approval', 'Naghihintay ng Approval', ['pca']],
        'completed' => ['Completed', 'Tapos Na', ['cmp']],
        'rejected' => ['Rejected', 'Tinanggihan', ['rej']],
        'cancelled' => ['Cancelled', 'Kinansela', ['cnc']],
    ];

    public function getTitle(): string|Htmlable
    {
        return WorkOrderFields::forReader('Work Order Updates', 'Mga Update sa Trabaho');
    }

    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make(WorkOrderFields::forReader('All', 'Lahat'))->badge(fn (): int => WorkOrderUpdateResource::getEloquentQuery()->count())];

        foreach (self::STATUS_TABS as $key => [$english, $tagalog, $statuses]) {
            $inStatus = fn (Builder $query): Builder => $query->whereHas('workOrder', fn (Builder $workOrder) => $workOrder->whereIn('wo_status_id', $statuses));

            $tabs[$key] = Tab::make(WorkOrderFields::forReader($english, $tagalog))
                ->badge(fn (): int => $inStatus(WorkOrderUpdateResource::getEloquentQuery())->count())
                ->modifyQueryUsing($inStatus);
        }

        return $tabs;
    }
}
