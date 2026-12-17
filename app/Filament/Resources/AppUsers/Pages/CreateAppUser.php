<?php

namespace App\Filament\Resources\AppUsers\Pages;

use App\Filament\Resources\AppUsers\AppUserResource;
use App\Mail\EmmsAccessGrantedMail;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Mail;
use Throwable;

class CreateAppUser extends CreateRecord
{
    protected static string $resource = AppUserResource::class;

    protected function afterCreate(): void
    {
        try {
            if (! $this->record->is_active) {
                return;
            }

            Mail::to($this->record->user_email)->queue(new EmmsAccessGrantedMail($this->record));

            Notification::make()
                ->title('Access email sent')
                ->body("Emailed to {$this->record->user_email}.")
                ->success()
                ->send();
        } catch (Throwable $e) {
            report($e);

            Notification::make()
                ->title('User created, but the email could not be sent')
                ->warning()
                ->persistent()
                ->send();
        }
    }
}
