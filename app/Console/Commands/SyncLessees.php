<?php

namespace App\Console\Commands;

use App\Services\AppSheet\AppSheetClient;
use App\Services\AppSheet\AppSheetLesseePusher;
use Illuminate\Console\Command;
use Throwable;

class SyncLessees extends Command
{
    protected $signature = 'lessees:sync';

    protected $description = 'Make the EMS lessees and the AppSheet lessees tab the same (adds what is missing on either side)';

    public function handle(AppSheetClient $client, AppSheetLesseePusher $pusher): int
    {
        if (! $client->isEnabled()) {
            $this->line('Sending to AppSheet is switched off (APPSHEET_PUSH_ENABLED) or not configured.');

            return self::SUCCESS;
        }

        try {
            $result = $pusher->syncAll();
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Added to EMS: {$result['pulled']}. Added to AppSheet: {$result['pushed']}. Renamed in AppSheet: {$result['renamed']}. Duplicate names in AppSheet skipped: {$result['skipped']}.");

        return self::SUCCESS;
    }
}
