<?php

namespace App\Jobs;

use App\Mail\InspectionActionRequiredMail;
use App\Models\MaintenanceInspection;
use App\Services\AppSheet\AppSheetClient;
use App\Services\Inspections\AppSheetInspectionPusher;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one inspection created or cancelled in EMS to AppSheet. It never throws: the outcome is kept on the
 * inspection (push_state / push_error), and inspections:push-pending tries failed ones again later.
 */
class PushInspectionToAppSheet implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    /**
     * At most one waiting job per inspection. The lock is let go when the job starts, so a cancel saved while it
     * runs queues its own job (two jobs never send at the same time: see the cache lock in handle()).
     */
    public int $uniqueFor = 300;

    public function __construct(public int $inspectionId) {}

    public function uniqueId(): string
    {
        return (string) $this->inspectionId;
    }

    public function handle(AppSheetClient $client, AppSheetInspectionPusher $pusher): void
    {
        // The queued job and inspections:push-pending must never send the same inspection at the same time.
        Cache::lock('appsheet-push-inspection-'.$this->inspectionId, $this->timeout)
            ->get(fn () => $this->send($client, $pusher));
    }

    private function send(AppSheetClient $client, AppSheetInspectionPusher $pusher): void
    {
        $inspection = MaintenanceInspection::query()->find($this->inspectionId);

        if ($inspection === null || ! in_array($inspection->push_state, [MaintenanceInspection::PUSH_PENDING, MaintenanceInspection::PUSH_FAILED], true)) {
            return;
        }

        // Sending is switched off (APPSHEET_PUSH_ENABLED): it stays waiting and goes out once it is switched on.
        if (! $client->isEnabled()) {
            return;
        }

        $inspection->forceFill([
            'push_attempts' => $inspection->push_attempts + 1,
            'push_attempted_at' => now(),
        ])->save();

        $isNewToAppSheet = $inspection->appsheet_created_at === null;

        try {
            $pusher->push($inspection);

            // A cancel saved while the inspection was being created in AppSheet goes out in the same run.
            $inspection->refresh();

            if ($inspection->isCancelled() && $inspection->appsheet_cancelled_at === null) {
                $pusher->push($inspection);
            }
        } catch (Throwable $exception) {
            Log::warning('Sending an inspection to AppSheet failed', [
                'inspection' => $inspection->inspection_no,
                'attempt' => $inspection->push_attempts,
                'message' => $exception->getMessage(),
            ]);

            $inspection->forceFill([
                'push_state' => MaintenanceInspection::PUSH_FAILED,
                'push_error' => mb_substr($exception->getMessage(), 0, 1000),
            ])->save();

            return;
        }

        // Not marked sent when a cancel came in after the check above: it stays waiting for the next run.
        MaintenanceInspection::query()
            ->whereKey($inspection->id)
            ->where(fn ($query) => $query
                ->whereNull('status_code')
                ->orWhere('status_code', '!=', MaintenanceInspection::CODE_CANCELLED)
                ->orWhereNotNull('appsheet_cancelled_at'))
            ->update([
                'push_state' => MaintenanceInspection::PUSH_SENT,
                'push_error' => null,
            ]);

        if ($isNewToAppSheet) {
            InspectionActionRequiredMail::queueFor($inspection->refresh());
        }
    }
}
