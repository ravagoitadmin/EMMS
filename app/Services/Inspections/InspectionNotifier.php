<?php

namespace App\Services\Inspections;

use App\Mail\InspectionStepMail;
use App\Models\AppUser;
use App\Models\MaintenanceInspection;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Tells people that an inspection needs them or moved on: an email (queued) and a bell notification in EMS.
 */
class InspectionNotifier
{
    /**
     * @param  iterable<AppUser>  $recipients  duplicates and people without an email are skipped
     */
    public function notify(MaintenanceInspection $inspection, iterable $recipients, string $heading, string $intro, string $url, ?string $remarks = null): void
    {
        /** @var Collection<int, AppUser> $people */
        $people = Collection::make($recipients)->filter(fn (AppUser $user): bool => $user->is_active)->unique('user_id');

        foreach ($people as $user) {
            Notification::make()
                ->title("{$heading} — {$inspection->inspection_no}")
                ->body(trim("{$inspection->equipment_name}. ".($remarks ?? '')))
                ->actions([Action::make('open')->label('Open')->url($url)->markAsRead()])
                ->sendToDatabase($user);

            if (filled($user->user_email)) {
                Mail::to($user->user_email)->queue((new InspectionStepMail($inspection, $url, $heading, $intro, $remarks))->afterCommit());
            }
        }
    }
}
