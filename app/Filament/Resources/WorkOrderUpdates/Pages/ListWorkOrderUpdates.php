<?php

namespace App\Filament\Resources\WorkOrderUpdates\Pages;

use App\Filament\Resources\WorkOrderUpdates\WorkOrderUpdateResource;
use App\Filament\Support\WorkOrderFields;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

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

    /** A technician's tabs are the same as on their Work Orders list. */
    private const TECHNICIAN_STATUS_TABS = [
        'in_progress' => ['In Progress', 'Ginagawa Pa', ['inprog']],
        'sent_back' => ['Sent Back', 'Ibinalik para Ayusin', ['rca']],
        'for_approval' => ['Pending Completion Approval', 'Naghihintay ng Approval', ['pca']],
        'completed' => ['Completed', 'Tapos Na', ['cmp']],
        'cancelled' => ['Cancelled', 'Kinansela', ['cnc']],
    ];

    public function getTitle(): string|Htmlable
    {
        return WorkOrderFields::forReader('Work Order Updates', 'Mga Update sa Trabaho');
    }

    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make(WorkOrderFields::forReader('All', 'Lahat'))->badge(fn (): int => WorkOrderUpdateResource::getEloquentQuery()->count())];

        $statusTabs = Auth::user()?->hasRole('technician') ? self::TECHNICIAN_STATUS_TABS : self::STATUS_TABS;

        foreach ($statusTabs as $key => [$english, $tagalog, $statuses]) {
            $inStatus = fn (Builder $query): Builder => $query->whereHas('workOrder', fn (Builder $workOrder) => $workOrder->whereIn('wo_status_id', $statuses));

            $tabs[$key] = Tab::make(WorkOrderFields::forReader($english, $tagalog))
                ->badge(fn (): int => $inStatus(WorkOrderUpdateResource::getEloquentQuery())->count())
                ->modifyQueryUsing($inStatus);
        }

        return $tabs;
    }
}
