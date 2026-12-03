<?php

namespace App\Jobs;

use App\Services\AppSheet\AppSheetClient;
use App\Services\AppSheet\AppSheetMemberPusher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one person's technician / verifier roles to AppSheet after their EMS account changed. A failure is retried
 * here, and the hourly appsheet:push-members puts right anything still missed.
 */
class PushMemberToAppSheet implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 120];

    /**
     * @param  list<string>  $emails  the current email, and the previous one when it was changed
     */
    public function __construct(public array $emails) {}

    public function handle(AppSheetClient $client, AppSheetMemberPusher $pusher): void
    {
        if (! $client->isEnabled()) {
            return;
        }

        foreach (array_unique(array_filter(array_map(fn (?string $email): string => strtolower(trim((string) $email)), $this->emails))) as $email) {
            $pusher->syncEmail($email);
        }
    }
}
