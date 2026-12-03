<?php

namespace App\Filament\Resources\InspectionChecklists\Pages;

use App\Filament\Resources\InspectionChecklists\InspectionChecklistResource;
use App\Jobs\PushChecklistToAppSheet;
use App\Models\InspectionChecklist;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditInspectionChecklist extends EditRecord
{
    protected static string $resource = InspectionChecklistResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()
                ->modalDescription('The template is also removed from AppSheet. Only templates no inspection was made from can be deleted.')
                ->after(fn (InspectionChecklist $record) => PushChecklistToAppSheet::dispatch(null, $record->appsheet_id)),
        ];
    }

    protected function afterSave(): void
    {
        /** @var InspectionChecklist $checklist */
        $checklist = $this->record;

        InspectionChecklistResource::sendToAppSheet($checklist);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
