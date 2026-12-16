<?php

namespace App\Console\Commands;

use App\Services\AppSheet\AppSheetClient;
use App\Services\AppSheet\AppSheetMemberPusher;
use Illuminate\Console\Command;
use Throwable;

class PushAppSheetMembers extends Command
{
    protected $signature = 'appsheet:push-members';

    protected $description = 'Send the EMS users and their roles to the AppSheet users / roles / user_role tabs (adds missing, removes taken-away roles)';

    public function handle(AppSheetClient $client, AppSheetMemberPusher $pusher): int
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

        $this->info("Roles added: {$result['added']}. Roles removed: {$result['removed']}. People added or updated: {$result['users']}. Role names added or renamed: {$result['roles']}. Departments added: {$result['departments']}.");

        return self::SUCCESS;
    }
}
