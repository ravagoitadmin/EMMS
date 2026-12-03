<?php

namespace App\Filament\Resources\MaintenanceInspections\Pages;

use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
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

        try {
            return app(InspectionManager::class)->create([
                'department_code' => (string) ($user->hasRole('super_admin') ? $data['department_code'] : $user->department?->dep_code),
                'equipment_id' => $data['equipment_id'],
                'inspection_checklist_id' => $data['inspection_checklist_id'],
                'technician_emails' => array_values((array) $data['technician_emails']),
                'verifier_emails' => array_values((array) ($data['verifier_emails'] ?? [])),
                'note' => $data['note'] ?? null,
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
        return 'Inspection created and being sent to AppSheet';
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
