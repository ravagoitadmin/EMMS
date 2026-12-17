<?php

namespace App\Filament\Resources\InspectionChecklists\Pages;

use App\Filament\Resources\InspectionChecklists\InspectionChecklistResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewInspectionChecklist extends ViewRecord
{
    protected static string $resource = InspectionChecklistResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
