<?php

namespace App\Filament\Resources\InspectionChecklists\Pages;

use App\Filament\Resources\InspectionChecklists\InspectionChecklistResource;
use App\Models\InspectionChecklist;
use Filament\Resources\Pages\CreateRecord;

class CreateInspectionChecklist extends CreateRecord
{
    protected static string $resource = InspectionChecklistResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // A manager's templates always belong to their own department.
        if (! auth()->user()->hasRole('super_admin')) {
            $data['department_code'] = auth()->user()->department?->dep_code;
        }

        abort_if(blank($data['department_code'] ?? null), 403, 'You have no department.');

        return $data;
    }

    protected function afterCreate(): void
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
