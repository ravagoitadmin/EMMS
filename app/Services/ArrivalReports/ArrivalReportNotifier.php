<?php

namespace App\Services\ArrivalReports;

use App\Filament\Resources\ArrivalReports\ArrivalReportResource;
use App\Mail\ArrivalReportMail;
use App\Models\AppUser;
use App\Models\ArrivalReport;
use App\Models\Department;
use App\Models\WorkOrder;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Tells the managers of the departments an arrival report was sent to: a bell in the app for everyone, and an email
 * when the report reaches them. A failure to deliver is reported but never stops the caller.
 */
class ArrivalReportNotifier
{
    public function reportCreated(ArrivalReport $report): void
    {
        $this->announce($report, $this->managers($report->responses()->pluck('department_id')->all()), self::extraEmails());
    }

    /**
     * An edited report was also sent to these departments.
     *
     * @param  list<int>  $departmentIds
     */
    public function reportSent(ArrivalReport $report, array $departmentIds): void
    {
        $this->announce($report, $this->managers($departmentIds));
    }

    /**
     * @param  Collection<int, AppUser>  $managers
     * @param  list<string>  $extraEmails
     */
    private function announce(ArrivalReport $report, Collection $managers, array $extraEmails = []): void
    {
        $url = ArrivalReportResource::getUrl('view', ['record' => $report]);

        $this->attempt(fn () => Notification::make()
            ->title('New arrival report: '.($report->asset?->eqm_name ?? 'a unit'))
            ->body($report->needs_work_order
                ? 'Please make a work order for it, or say that none is needed.'
                : 'For your information only. No work order is needed.')
            ->actions([Action::make('view')->label('Open report')->url($url)])
            ->sendToDatabase($managers));

        $emails = $managers->pluck('user_email')
            ->concat($extraEmails)
            ->filter()
            ->unique(fn (string $email): string => strtolower($email))
            ->values()
            ->all();

        if ($emails !== []) {
            $this->attempt(fn () => Mail::to($emails)->queue(new ArrivalReportMail($report, $url)));
        }
    }

    public function reopened(ArrivalReport $report, int $departmentId, WorkOrder $workOrder): void
    {
        $what = $workOrder->wo_status_id === 'cnc' ? 'cancelled' : 'rejected';
        $url = ArrivalReportResource::getUrl('view', ['record' => $report]);
        $department = Department::query()->whereKey($departmentId)->value('dep_name');

        $this->attempt(fn () => Notification::make()
            ->warning()
            ->title('Arrival report is pending again: '.($report->asset?->eqm_name ?? 'a unit'))
            ->body("Work order {$workOrder->wo_no} was {$what}. {$department} has no work order for this report now.")
            ->actions([Action::make('view')->label('Open report')->url($url)])
            ->sendToDatabase($this->managers([$departmentId])));
    }

    /**
     * Active managers of the given maintenance departments.
     *
     * @param  list<int>  $departmentIds
     * @return Collection<int, AppUser>
     */
    private function managers(array $departmentIds): Collection
    {
        return AppUser::query()
            ->role('manager')
            ->where('is_active', true)
            ->whereIn('user_dep_id', Department::query()
                ->where('is_maintenance', true)
                ->whereKey($departmentIds)
                ->pluck('dep_id'))
            ->get();
    }

    /**
     * Shared mailboxes that get the new report email too (config/arrival_reports.php).
     *
     * @return list<string>
     */
    private static function extraEmails(): array
    {
        return collect(explode(',', (string) config('arrival_reports.emails')))
            ->map(fn (string $email): string => trim($email))
            ->filter(fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->values()
            ->all();
    }

    private function attempt(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
