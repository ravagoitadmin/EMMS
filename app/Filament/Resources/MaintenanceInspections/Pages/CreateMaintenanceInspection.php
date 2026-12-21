<?php

namespace App\Filament\Resources\MaintenanceInspections\Pages;

use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
use App\Filament\Resources\MaintenanceInspections\Schemas\MaintenanceInspectionForm;
use App\Services\Inspections\InspectionManager;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateMaintenanceInspection extends CreateRecord
{
    protected static string $resource = MaintenanceInspectionResource::class;

    protected static bool $canCreateAnother = false;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $user = auth()->user();
        $inspections = app(InspectionManager::class);

        try {
            if (MaintenanceInspectionForm::isRequestMode()) {
                return $inspections->requestInspection([
                    'department_code' => (string) $data['department_code'],
                    'equipment_id' => $data['equipment_id'],
                    'inspection_checklist_id' => $data['inspection_checklist_id'],
                    'requested_at' => $data['requested_at'] ?? null,
                    'note' => $data['note'] ?? null,
                    'attachments' => array_values((array) ($data['attachments'] ?? [])),
                ], $user);
            }

            return $inspections->create([
                'department_code' => (string) ($user->hasRole('super_admin') ? $data['department_code'] : $user->department?->dep_code),
                'equipment_id' => $data['equipment_id'],
                'inspection_checklist_id' => $data['inspection_checklist_id'],
                'technician_emails' => array_values((array) $data['technician_emails']),
                'verifier_emails' => array_values((array) ($data['verifier_emails'] ?? [])),
                'requested_at' => $data['requested_at'] ?? null,
                'note' => $data['note'] ?? null,
                'attachments' => array_values((array) ($data['attachments'] ?? [])),
            ], $user);
        } catch (AuthorizationException $exception) {
            abort(403, $exception->getMessage());
        } catch (ValidationException $exception) {
            // Show each message under its field.
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => ["data.{$field}" => $messages])
                ->all());
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return MaintenanceInspectionForm::isRequestMode()
            ? 'Request sent to the department manager'
            : 'Inspection created and the technicians are told';
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
