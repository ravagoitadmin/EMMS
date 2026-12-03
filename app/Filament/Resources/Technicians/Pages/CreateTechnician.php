<?php

namespace App\Filament\Resources\Technicians\Pages;

use App\Filament\Resources\Technicians\TechnicianResource;
use App\Jobs\PushMemberToAppSheet;
use App\Models\Department;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateTechnician extends CreateRecord
{
    protected static string $resource = TechnicianResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // A manager's members join the manager's own department, whatever the request says.
        if (! auth()->user()->hasRole('super_admin')) {
            $data['user_dep_id'] = auth()->user()->user_dep_id;
        }

        if (! Department::query()->whereKey($data['user_dep_id'] ?? null)->where('is_maintenance', true)->exists()) {
            throw ValidationException::withMessages(['data.user_dep_id' => 'Choose a maintenance department.']);
        }

        return $data;
    }

    /** Technicians and verifiers use AppSheet: send their roles, department and name there. */
    protected function afterCreate(): void
    {
        PushMemberToAppSheet::dispatch([(string) $this->record->user_email])->afterCommit();
    }
}
