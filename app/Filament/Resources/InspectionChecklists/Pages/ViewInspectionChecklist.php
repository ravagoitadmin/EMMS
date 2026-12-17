<?php

namespace App\Filament\Resources\InspectionChecklists\Pages;

use App\Filament\Concerns\HasRecordNavigation;
use App\Filament\Resources\InspectionChecklists\InspectionChecklistResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewInspectionChecklist extends ViewRecord
{
    use HasRecordNavigation;

    protected static string $resource = InspectionChecklistResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
