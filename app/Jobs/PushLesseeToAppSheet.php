<?php

namespace App\Jobs;

use App\Models\Lessee;
use App\Services\AppSheet\AppSheetClient;
use App\Services\AppSheet\AppSheetLesseePusher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a lessee added or renamed in EMS to the AppSheet "lessees" tab, or removes a deleted one
 * ($removedAppSheetId). A failure is logged; `php artisan lessees:sync` puts everything right again.
 */
class PushLesseeToAppSheet implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public ?int $lesseeId, public ?string $removedAppSheetId = null) {}

    public function handle(AppSheetClient $client, AppSheetLesseePusher $pusher): void
    {
        if (! $client->isEnabled()) {
            return;
        }

        try {
            if ($this->removedAppSheetId !== null) {
                $pusher->remove($this->removedAppSheetId);

                return;
            }

            $lessee = Lessee::query()->find($this->lesseeId);

            if ($lessee !== null) {
                $pusher->push($lessee);
            }
        } catch (Throwable $exception) {
            Log::warning('Sending a lessee to AppSheet failed', ['lessee' => $this->lesseeId ?? $this->removedAppSheetId, 'message' => $exception->getMessage()]);
        }
    }
}
