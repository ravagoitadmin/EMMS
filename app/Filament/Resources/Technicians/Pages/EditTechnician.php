<?php

namespace App\Filament\Resources\Technicians\Pages;

use App\Filament\Resources\Technicians\TechnicianResource;
use App\Filament\Support\UserDeleteActions;
use App\Jobs\PushMemberToAppSheet;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditTechnician extends EditRecord
{
    protected static string $resource = TechnicianResource::class;

    /** The email before saving, so AppSheet can drop the roles of the old address when it changes. */
    protected ?string $emailBeforeSave = null;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            UserDeleteActions::delete(),
        ];
    }

    protected function beforeSave(): void
    {
        $this->emailBeforeSave = $this->record->getOriginal('user_email');
    }

    /** Technicians and verifiers use AppSheet: send their roles, department and name there. */
    protected function afterSave(): void
    {
        PushMemberToAppSheet::dispatch(array_values(array_filter([$this->record->user_email, $this->emailBeforeSave])))->afterCommit();
    }
}
