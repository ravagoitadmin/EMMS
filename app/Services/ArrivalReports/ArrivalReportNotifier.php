<?php

namespace App\Services\ArrivalReports;

use App\Filament\Resources\ArrivalReports\ArrivalReportResource;
use App\Mail\ArrivalReportMail;
use App\Models\AppUser;
use App\Models\ArrivalReport;
use App\Models\Department;
use App\Models\WorkOrder;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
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

        $emails = $managers->pluck('user_email')
            ->concat(self::extraEmails())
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

    /**
     * Form rule for a user's email: a mailbox that only receives emails cannot be made a user account. An account
     * that already has the address is left alone.
     *
     * @return Closure(?Model): Closure
     */
    public static function notAUserRule(): Closure
    {
        return fn (?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
            $email = strtolower(trim((string) $value));

            if ($email === strtolower((string) $record?->getAttribute('user_email'))) {
                return;
            }

            if (in_array($email, array_map('strtolower', self::extraEmails()), true)) {
                $fail('This address only receives the arrival report emails. It cannot be a user account.');
            }
        };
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
