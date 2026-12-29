<?php

namespace App\Filament\Resources\TechnicianWorkOrders\Pages;

use App\Filament\Resources\TechnicianWorkOrders\TechnicianWorkOrderResource;
use App\Filament\Support\WorkOrderFields;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ListTechnicianWorkOrders extends ListRecords
{
    protected static string $resource = TechnicianWorkOrderResource::class;

    /** The key is also what a link gives as ?tab=, as the dashboard's "Submitted Work Orders" card does with pca. */
    private const STATUS_TABS = [
        'pending' => ['New Request', 'Naghihintay', ['pnd', 'pndwor']],
        'inprog' => ['In Progress', 'Ginagawa Pa', ['inprog']],
        'rca' => ['Sent Back', 'Ibinalik para Ayusin', ['rca']],
        'pca' => ['Waiting for Approval', 'Naghihintay ng Approval', ['pca']],
        'cmp' => ['Completed', 'Tapos Na', ['cmp']],
        'rej' => ['Rejected', 'Tinanggihan', ['rej']],
        'cnc' => ['Cancelled', 'Kinansela', ['cnc']],
    ];

    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make(WorkOrderFields::forReader('All', 'Lahat'))->badge(fn (): int => TechnicianWorkOrderResource::getEloquentQuery()->count())];

        foreach (self::STATUS_TABS as $key => [$english, $tagalog, $statuses]) {
            if (Auth::user()?->hasRole('technician') && array_diff($statuses, TechnicianWorkOrderResource::STATUSES_HIDDEN_FROM_TECHNICIANS) === []) {
                continue;
            }

            $tabs[$key] = Tab::make(WorkOrderFields::forReader($english, $tagalog))
                ->badge(fn (): int => TechnicianWorkOrderResource::getEloquentQuery()->whereIn('wo_status_id', $statuses)->count())
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('wo_status_id', $statuses));
        }

        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
