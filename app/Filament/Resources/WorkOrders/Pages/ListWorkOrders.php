<?php

namespace App\Filament\Resources\WorkOrders\Pages;

use App\Filament\Exports\WorkOrderExporter;
use App\Filament\Resources\WorkOrders\WorkOrderResource;
use App\Filament\Support\ExportPreviewAction;
use App\Models\WorkOrder;
use Filament\Actions\CreateAction;
use Filament\Actions\ExportAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ListWorkOrders extends ListRecords
{
    protected static string $resource = WorkOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ExportPreviewAction::make()
                ->exporter(WorkOrderExporter::class)
                ->authorize(fn () => Auth::user()->can('previewExport', WorkOrder::class)),
            ExportAction::make()
                ->exporter(WorkOrderExporter::class)
                ->color('gray')
                ->authorize(fn () => Auth::user()->can('export', WorkOrder::class)),
            CreateAction::make(),
        ];
    }

    protected function getBaseQuery(): Builder
    {
        $query = WorkOrder::query();

        if (! Auth::user()?->hasRole('super_admin')) {
            $query->where('wo_dep_id', Auth::user()?->user_dep_id);
        }

        return $query;
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All')
                ->badge(fn () => $this->getBaseQuery()->count()),

            'pndwor' => Tab::make('New Request - Waiting for Manager')
                ->badge(fn () => $this->getBaseQuery()->where('wo_status_id', 'pndwor')->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->where('wo_status_id', 'pndwor')),

            'inprog' => Tab::make('Work Order In Progress')
                ->badge(fn () => $this->getBaseQuery()->where('wo_status_id', 'inprog')->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->where('wo_status_id', 'inprog')),

            // 'pca' => Tab::make('Pending Completion Approval')
            //     ->badge(fn() => $this->getBaseQuery()->where('wo_status_id', 'pca')->count())
            //     ->modifyQueryUsing(fn(Builder $query) => $query->where('wo_status_id', 'pca')),

            // 'rca' => Tab::make('Rejected Completion Approval')
            //     ->badge(fn() => $this->getBaseQuery()->where('wo_status_id', 'rca')->count())
            //     ->modifyQueryUsing(fn(Builder $query) => $query->where('wo_status_id', 'rca')),

            'rej' => Tab::make('Rejected Work Order')
                ->badge(fn () => $this->getBaseQuery()->where('wo_status_id', 'rej')->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->where('wo_status_id', 'rej')),

            'cnc' => Tab::make('Cancelled Work Order')
                ->badge(fn () => $this->getBaseQuery()->where('wo_status_id', 'cnc')->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->where('wo_status_id', 'cnc')),

            'cmp' => Tab::make('Completed Work Order')
                ->badge(fn () => $this->getBaseQuery()->where('wo_status_id', 'cmp')->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->where('wo_status_id', 'cmp')),
        ];
    }
}
