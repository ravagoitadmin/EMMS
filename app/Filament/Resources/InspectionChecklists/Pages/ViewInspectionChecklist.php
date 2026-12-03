<?php

namespace App\Filament\Resources\InspectionChecklists\Pages;

use App\Filament\Resources\InspectionChecklists\InspectionChecklistResource;
use App\Models\InspectionChecklist;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewInspectionChecklist extends ViewRecord
{
    protected static string $resource = InspectionChecklistResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('resend')
                ->label('Send to AppSheet again')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->visible(fn (InspectionChecklist $record): bool => $record->push_state === InspectionChecklist::PUSH_FAILED)
                ->authorize(fn (InspectionChecklist $record): bool => auth()->user()->can('update', $record))
                ->action(function (InspectionChecklist $record): void {
                    InspectionChecklistResource::sendToAppSheet($record);

                    Notification::make()->title('Sending to AppSheet')->body('The status updates in a moment.')->success()->send();
                }),
            EditAction::make(),
        ];
    }
}
