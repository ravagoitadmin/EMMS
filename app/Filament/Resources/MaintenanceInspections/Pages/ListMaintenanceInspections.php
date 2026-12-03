<?php

namespace App\Filament\Resources\MaintenanceInspections\Pages;

use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMaintenanceInspections extends ListRecords
{
    protected static string $resource = MaintenanceInspectionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('New Inspection'),
        ];
    }
}
