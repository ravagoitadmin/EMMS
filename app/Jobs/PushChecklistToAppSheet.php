<?php

namespace App\Jobs;

use App\Models\InspectionChecklist;
use App\Services\AppSheet\AppSheetChecklistPusher;
use App\Services\AppSheet\AppSheetClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a checklist template saved in EMS to AppSheet, or removes a deleted one ($removedAppSheetId). The outcome is
 * kept on the template (push_state / push_error); inspections:push-pending retries failed ones.
 */
class PushChecklistToAppSheet implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public ?int $checklistId, public ?string $removedAppSheetId = null) {}

    public function handle(AppSheetClient $client, AppSheetChecklistPusher $pusher): void
    {
        if (! $client->isEnabled()) {
            return;
        }

        if ($this->removedAppSheetId !== null) {
            try {
                $pusher->remove($this->removedAppSheetId);
            } catch (Throwable $exception) {
                Log::warning('Removing a checklist template from AppSheet failed', ['checklist' => $this->removedAppSheetId, 'message' => $exception->getMessage()]);
            }

            return;
        }

        Cache::lock('appsheet-push-checklist-'.$this->checklistId, $this->timeout)->get(function () use ($pusher): void {
            $checklist = InspectionChecklist::query()->find($this->checklistId);

            if ($checklist === null) {
                return;
            }

            try {
                $pusher->push($checklist);
            } catch (Throwable $exception) {
                Log::warning('Sending a checklist template to AppSheet failed', ['checklist' => $checklist->name, 'message' => $exception->getMessage()]);

                $checklist->forceFill(['push_state' => InspectionChecklist::PUSH_FAILED, 'push_error' => mb_substr($exception->getMessage(), 0, 1000)])->saveQuietly();

                return;
            }

            $checklist->forceFill(['push_state' => InspectionChecklist::PUSH_SENT, 'push_error' => null, 'pushed_at' => now()])->saveQuietly();
        });
    }
}
