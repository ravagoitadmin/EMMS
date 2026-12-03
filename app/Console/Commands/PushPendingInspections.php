<?php

namespace App\Console\Commands;

use App\Jobs\PushChecklistToAppSheet;
use App\Jobs\PushInspectionToAppSheet;
use App\Models\InspectionChecklist;
use App\Models\MaintenanceInspection;
use App\Services\AppSheet\AppSheetClient;
use Illuminate\Console\Command;

class PushPendingInspections extends Command
{
    protected $signature = 'inspections:push-pending
        {--all : Retry every waiting or failed inspection now, ignoring the wait between attempts}
        {--limit=25 : Most inspections to send in one run}';

    protected $description = 'Send AppSheet the inspections created or cancelled in EMS, and checklist templates, that it has not received yet (retries failed sends)';

    /**
     * A failed send waits longer after each attempt (1, 2, 4 ... minutes, at most an hour), so a long AppSheet or
     * network outage does not cause a call every minute. A waiting one is picked up when its queued job was lost.
     */
    public function handle(AppSheetClient $client): int
    {
        if (! $client->isEnabled()) {
            $this->line('Sending to AppSheet is switched off (APPSHEET_PUSH_ENABLED) or not configured.');

            return self::SUCCESS;
        }

        $due = MaintenanceInspection::query()
            ->awaitingPush()
            ->orderBy('id')
            ->get(['id', 'inspection_no', 'push_state', 'push_attempts', 'push_attempted_at'])
            ->filter(fn (MaintenanceInspection $inspection): bool => $this->option('all') || $this->isDue($inspection))
            ->take(max(1, (int) $this->option('limit')));

        foreach ($due as $inspection) {
            PushInspectionToAppSheet::dispatchSync($inspection->id);

            $state = MaintenanceInspection::query()->whereKey($inspection->id)->value('push_state');
            $this->line("{$inspection->inspection_no}: {$state}");
        }

        // Checklist templates whose send failed, or whose job was lost, at most once every 10 minutes each.
        $templates = InspectionChecklist::query()
            ->whereIn('push_state', [InspectionChecklist::PUSH_PENDING, InspectionChecklist::PUSH_FAILED])
            ->where('updated_at', '<=', now()->subMinutes(2))
            ->where(fn ($query) => $query->whereNull('pushed_at')->orWhere('pushed_at', '<=', now()->subMinutes(10)))
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get(['id', 'name']);

        foreach ($templates as $template) {
            // Remember the attempt even when it fails, so a broken template is not retried every minute.
            $template->forceFill(['pushed_at' => now()])->saveQuietly();
            PushChecklistToAppSheet::dispatchSync($template->id);
            $this->line("Checklist {$template->name}: ".InspectionChecklist::query()->whereKey($template->id)->value('push_state'));
        }

        if ($due->isEmpty() && $templates->isEmpty()) {
            $this->line('Nothing to send.');
        }

        return self::SUCCESS;
    }

    private function isDue(MaintenanceInspection $inspection): bool
    {
        if ($inspection->push_attempted_at === null) {
            return true;
        }

        $waitMinutes = $inspection->push_state === MaintenanceInspection::PUSH_PENDING
            ? 2
            : min(60, 2 ** max(0, $inspection->push_attempts - 1));

        return $inspection->push_attempted_at->lte(now()->subMinutes($waitMinutes));
    }
}
