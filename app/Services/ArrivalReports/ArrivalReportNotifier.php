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
 * Tells the maintenance managers about an arrival report: a bell in the app for everyone, and an email when a new
 * report is made. A failure to deliver is reported but never stops the caller.
 */
class ArrivalReportNotifier
{
    public function reportCreated(ArrivalReport $report): void
    {
        $managers = $this->managers();
        $url = ArrivalReportResource::getUrl('view', ['record' => $report]);

        $this->attempt(fn () => Notification::make()
            ->title('New arrival report: '.($report->asset?->eqm_name ?? 'a unit'))
            ->body('Please make a work order for it, or say that none is needed.')
            ->actions([Action::make('view')->label('Open report')->url($url)])
            ->sendToDatabase($managers));

        $emails = $managers->pluck('user_email')->filter()->unique()->values()->all();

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
            ->sendToDatabase($this->managers($departmentId)));
    }

    /**
     * Active managers of the maintenance departments (or of one of them).
     *
     * @return Collection<int, AppUser>
     */
    private function managers(?int $departmentId = null): Collection
    {
        return AppUser::query()
            ->role('manager')
            ->where('is_active', true)
            ->whereIn('user_dep_id', Department::query()
                ->where('is_maintenance', true)
                ->when($departmentId, fn ($query) => $query->whereKey($departmentId))
                ->pluck('dep_id'))
            ->get();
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
