<?php

namespace App\Filament\Resources\ArrivalReports\Pages;

use App\Filament\Concerns\HasRecordNavigation;
use App\Filament\Resources\ArrivalReports\Actions\CreateArrivalReportAction;
use App\Filament\Resources\ArrivalReports\Actions\DepartmentResponseActions;
use App\Filament\Resources\ArrivalReports\ArrivalReportResource;
use Filament\Resources\Pages\ViewRecord;

class ViewArrivalReport extends ViewRecord
{
    use HasRecordNavigation;

    protected static string $resource = ArrivalReportResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateArrivalReportAction::edit(), ...DepartmentResponseActions::all()];
    }

    /**
     * Open the same report again, so its answers, buttons and history show what was just saved.
     */
    public function reload(): void
    {
        $this->redirect(ArrivalReportResource::getUrl('view', ['record' => $this->getRecord()]), navigate: true);
    }
}
