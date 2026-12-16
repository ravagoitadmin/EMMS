<?php

namespace App\Filament\Resources\AdminManagers\Pages;

use App\Filament\Resources\AdminManagers\AdminManagerResource;
use App\Filament\Support\UserDeleteActions;
use App\Jobs\PushMemberToAppSheet;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditAdminManager extends EditRecord
{
    protected static string $resource = AdminManagerResource::class;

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

    protected function afterSave(): void
    {
        PushMemberToAppSheet::dispatch(array_values(array_filter([$this->record->user_email, $this->emailBeforeSave])))->afterCommit();
    }
}
