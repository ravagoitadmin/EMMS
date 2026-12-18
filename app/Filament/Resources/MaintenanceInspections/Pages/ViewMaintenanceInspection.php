<?php

namespace App\Filament\Resources\MaintenanceInspections\Pages;

use App\Filament\Concerns\HasDetailsTab;
use App\Filament\Concerns\HasRecordNavigation;
use App\Filament\Concerns\ShowsStatusUnderHeading;
use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
use App\Filament\Resources\MaintenanceInspections\Schemas\MaintenanceInspectionForm;
use App\Models\MaintenanceInspection;
use App\Services\Inspections\InspectionManager;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class ViewMaintenanceInspection extends ViewRecord
{
    use HasDetailsTab;
    use HasRecordNavigation;
    use ShowsStatusUnderHeading;

    protected static string $resource = MaintenanceInspectionResource::class;

    /**
     * @return array{0: string, 1: 'asc'|'desc'}
     */
    protected function getRecordNavigationOrder(): array
    {
        return ['requested_at', 'desc'];
    }

    /**
     * What the person can do with this inspection right now. Each button shows only when they may use it.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('doInspection')
                ->label('Answer Inspection')
                ->icon('heroicon-o-clipboard-document-check')
                ->size('lg')
                ->visible(fn (MaintenanceInspection $record): bool => auth()->user()->can('answer', $record))
                ->url(fn (MaintenanceInspection $record): string => MaintenanceInspectionResource::getUrl('answer', ['record' => $record])),

            Action::make('approveInspection')
                ->label('Approve Inspection')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->size('lg')
                ->visible(fn (MaintenanceInspection $record): bool => auth()->user()->can('verify', $record))
                ->modalHeading('Approve this inspection?')
                ->schema([
                    Textarea::make('remarks')->label('Remarks (optional)')->rows(3)->maxLength(1000),
                ])
                ->action(fn (MaintenanceInspection $record, array $data) => $this->perform(
                    fn (InspectionManager $inspections) => $inspections->verify($record, auth()->user(), true, $data['remarks'] ?? null, null),
                    'Inspection approved',
                )),

            Action::make('sendBackInspection')
                ->label('Send Back to Technician')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('danger')
                ->size('lg')
                ->visible(fn (MaintenanceInspection $record): bool => auth()->user()->can('verify', $record))
                ->modalHeading('Send back to the technician')
                ->modalDescription('The technician sees your reason, fixes it and submits again.')
                ->schema([
                    Textarea::make('remarks')->label('What needs fixing')->required()->rows(3)->maxLength(1000),
                ])
                ->action(fn (MaintenanceInspection $record, array $data) => $this->perform(
                    fn (InspectionManager $inspections) => $inspections->verify($record, auth()->user(), false, $data['remarks'], null),
                    'Sent back to the technician',
                )),

            Action::make('approveRequest')
                ->label('Approve & Assign Technicians')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->size('lg')
                ->visible(fn (MaintenanceInspection $record): bool => auth()->user()->can('approve', $record))
                ->modalHeading('Approve & Assign Technicians')
                ->modalDescription('Choose who does the inspection. They are told right away.')
                ->schema(fn (MaintenanceInspection $record): array => [
                    Select::make('technician_emails')
                        ->label('Assigned Technicians')
                        ->options(MaintenanceInspectionForm::people('technician', $record->department_code))
                        ->multiple()
                        ->required()
                        ->native(false)
                        ->searchable(),
                    Select::make('verifier_emails')
                        ->label('Assigned Verifiers')
                        ->options(MaintenanceInspectionForm::people('verifier', $record->department_code))
                        ->multiple()
                        ->native(false)
                        ->searchable()
                        ->helperText('Optional. Without a verifier the inspection is completed when the technician submits.'),
                    Textarea::make('remarks')->label('Remarks (optional)')->rows(2)->maxLength(1000),
                ])
                ->action(fn (MaintenanceInspection $record, array $data) => $this->perform(
                    fn (InspectionManager $inspections) => $inspections->approveRequest($record, auth()->user(), array_values($data['technician_emails']), array_values($data['verifier_emails'] ?? []), $data['remarks'] ?? null),
                    'Request approved and the technicians are told',
                )),

            Action::make('rejectRequest')
                ->label('Decline Request')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->size('lg')
                ->visible(fn (MaintenanceInspection $record): bool => auth()->user()->can('approve', $record))
                ->modalHeading('Decline Request')
                ->schema([
                    Textarea::make('remarks')->label('Reason')->required()->rows(3)->maxLength(1000),
                ])
                ->action(fn (MaintenanceInspection $record, array $data) => $this->perform(
                    fn (InspectionManager $inspections) => $inspections->rejectRequest($record, auth()->user(), $data['remarks']),
                    'Request rejected',
                )),

            Action::make('cancelInspection')
                ->label('Cancel Inspection')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (MaintenanceInspection $record): bool => auth()->user()->can('cancel', $record))
                ->requiresConfirmation()
                ->modalHeading(fn (MaintenanceInspection $record): string => "Cancel inspection {$record->inspection_no}?")
                ->modalDescription('It is marked Cancelled with your reason in its log, and the people on it are told. Nothing is deleted.')
                ->modalSubmitActionLabel('Yes, cancel it')
                ->schema([
                    Textarea::make('remarks')
                        ->label('Reason')
                        ->required()
                        ->maxLength(1000)
                        ->rows(3),
                ])
                ->action(fn (MaintenanceInspection $record, array $data) => $this->perform(
                    fn (InspectionManager $inspections) => $inspections->cancel($record, $data['remarks'], auth()->user()),
                    'Inspection cancelled',
                )),
        ];
    }

    /**
     * Runs a step, then refreshes the page so the buttons match the new status.
     *
     * @param  Closure(InspectionManager): mixed  $step
     */
    private function perform(Closure $step, string $doneMessage): void
    {
        try {
            $step(app(InspectionManager::class));
        } catch (ValidationException $exception) {
            Notification::make()->title('Not done')->body(collect($exception->errors())->flatten()->first())->danger()->send();

            return;
        } catch (AuthorizationException) {
            Notification::make()->title('You can no longer do this')->body('The inspection has moved on.')->danger()->send();
            $this->record->refresh();

            return;
        }

        Notification::make()->title($doneMessage)->success()->send();
        $this->record->refresh();
        $this->refreshFormData(['status', 'status_code', 'closed_at', 'cancel_remarks']);
        $this->dispatch('$refresh');
    }
}
