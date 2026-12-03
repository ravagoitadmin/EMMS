<?php

namespace App\Filament\Resources\MaintenanceInspections\Pages;

use App\Filament\Concerns\HasDetailsTab;
use App\Filament\Concerns\HasRecordNavigation;
use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
use App\Jobs\PushInspectionToAppSheet;
use App\Models\MaintenanceInspection;
use App\Services\Inspections\InspectionManager;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;

class ViewMaintenanceInspection extends ViewRecord
{
    use HasDetailsTab;
    use HasRecordNavigation;

    protected static string $resource = MaintenanceInspectionResource::class;

    /**
     * @return array{0: string, 1: 'asc'|'desc'}
     */
    protected function getRecordNavigationOrder(): array
    {
        return ['requested_at', 'desc'];
    }

    /**
     * Sending runs in the background after the page has loaded, so while it is waiting or retrying the page checks
     * the record again every few seconds until it is sent.
     */
    public function getFooter(): ?View
    {
        return view('filament.pages.inspection-appsheet-poll', [
            'isWaitingForAppSheet' => $this->isWaitingForAppSheet(),
        ]);
    }

    public function refreshAppSheetState(): void
    {
        $this->record->refresh();
    }

    public function isWaitingForAppSheet(): bool
    {
        return in_array($this->record->push_state, [MaintenanceInspection::PUSH_PENDING, MaintenanceInspection::PUSH_FAILED], true);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('resend')
                ->label('Send to AppSheet again')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->visible(fn (MaintenanceInspection $record): bool => $record->push_state === MaintenanceInspection::PUSH_FAILED)
                ->authorize(fn (MaintenanceInspection $record): bool => auth()->user()->can('resend', $record))
                ->action(function (MaintenanceInspection $record): void {
                    $record->forceFill(['push_state' => MaintenanceInspection::PUSH_PENDING, 'push_error' => null])->save();
                    PushInspectionToAppSheet::dispatch($record->id);

                    Notification::make()->title('Sending to AppSheet')->body('The status updates in a moment.')->success()->send();
                }),

            Action::make('cancelInspection')
                ->label('Cancel Inspection')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (MaintenanceInspection $record): bool => ! $record->isClosed())
                ->authorize(fn (MaintenanceInspection $record): bool => auth()->user()->can('cancel', $record))
                ->requiresConfirmation()
                ->modalHeading(fn (MaintenanceInspection $record): string => "Cancel inspection {$record->inspection_no}?")
                ->modalDescription('It is marked Cancelled here and in AppSheet, with your reason in its log. Nothing is deleted.')
                ->modalSubmitActionLabel('Yes, cancel it')
                ->schema([
                    Textarea::make('remarks')
                        ->label('Reason')
                        ->required()
                        ->maxLength(1000)
                        ->rows(3),
                ])
                ->action(function (MaintenanceInspection $record, array $data, Action $action): void {
                    try {
                        app(InspectionManager::class)->cancel($record, $data['remarks'], auth()->user());
                    } catch (ValidationException $exception) {
                        Notification::make()->title('Not cancelled')->body(collect($exception->errors())->flatten()->first())->danger()->send();
                        $action->halt();
                    }

                    Notification::make()->title('Inspection cancelled')->body('AppSheet is being updated.')->success()->send();
                    $this->refreshFormData(['status', 'cancel_remarks', 'closed_at', 'push_state', 'push_error']);
                }),
        ];
    }
}
