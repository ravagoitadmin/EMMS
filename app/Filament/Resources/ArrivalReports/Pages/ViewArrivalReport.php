<?php

namespace App\Filament\Resources\ArrivalReports\Pages;

use App\Filament\Resources\ArrivalReports\Actions\CreateArrivalReportAction;
use App\Filament\Resources\ArrivalReports\Actions\DepartmentResponseActions;
use App\Filament\Resources\ArrivalReports\ArrivalReportResource;
use Filament\Resources\Pages\ViewRecord;

class ViewArrivalReport extends ViewRecord
{
    protected static string $resource = ArrivalReportResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateArrivalReportAction::edit(), ...DepartmentResponseActions::all()];
    }
}
