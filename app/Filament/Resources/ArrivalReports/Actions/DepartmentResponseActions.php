<?php

namespace App\Filament\Resources\ArrivalReports\Actions;

use App\Filament\Resources\ArrivalReports\Pages\ViewArrivalReport;
use App\Filament\Resources\WorkOrders\WorkOrderResource;
use App\Models\AppUser;
use App\Models\ArrivalReport;
use App\Models\ArrivalReportResponse;
use App\Models\WorkOrder;
use App\Services\ArrivalReports\ArrivalReportService;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * The three ways a maintenance department answers an arrival report. A manager answers for their own department
 * only, and may change the answer later.
 */
class DepartmentResponseActions
{
    /**
     * @return list<Action>
     */
    public static function all(): array
    {
        return [self::createWorkOrder(), self::workOrderMade(), self::notNeeded()];
    }

    public static function createWorkOrder(): Action
    {
        return Action::make('createWorkOrderForReport')
            ->label('Create work order')
            ->icon(Heroicon::OutlinedPlusCircle)
            ->color('primary')
            ->visible(fn (ArrivalReport $record): bool => self::canRespond($record) && (Auth::user()?->can('create', WorkOrder::class) ?? false))
            ->url(fn (ArrivalReport $record): string => WorkOrderResource::getUrl('create', ['arrival_report' => $record->getKey()]));
    }

    public static function workOrderMade(): Action
    {
        return Action::make('workOrderMade')
            ->label('Work order made')
            ->icon(Heroicon::OutlinedLink)
            ->color('success')
            ->modalHeading('Work order made for this report')
            ->modalDescription('Choose the work orders your department already made for this unit.')
            ->modalSubmitActionLabel('Link work orders')
            ->visible(fn (ArrivalReport $record): bool => self::canRespond($record))
            ->schema(fn (ArrivalReport $record): array => [
                Select::make('work_order_ids')
                    ->label('Work orders')
                    ->multiple()
                    ->required()
                    ->options(fn (): array => self::linkableWorkOrders($record))
                    ->helperText('Only work orders of this unit and your department, not cancelled or rejected.'),
            ])
            ->action(function (array $data, ArrivalReport $record, Action $action, ViewArrivalReport $livewire): void {
                try {
                    app(ArrivalReportService::class)->linkWorkOrders($record, self::departmentId(), array_map('intval', $data['work_order_ids']), self::user());
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()->title('Work orders linked')->success()->send();
                $livewire->reload();
            });
    }

    public static function notNeeded(): Action
    {
        return Action::make('noWorkOrderNeeded')
            ->label('No work order needed')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('gray')
            ->modalHeading('No work order needed')
            ->modalDescription('Work orders your department linked to this report are unlinked, not cancelled.')
            ->modalSubmitActionLabel('Save')
            ->visible(fn (ArrivalReport $record): bool => self::canRespond($record))
            ->schema([self::reasonField()])
            ->action(function (array $data, ArrivalReport $record, Action $action, ViewArrivalReport $livewire): void {
                try {
                    app(ArrivalReportService::class)->markNotNeeded($record, self::departmentId(), $data['reason'] ?? null, self::user());
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()->title('Saved')->success()->send();
                $livewire->reload();
            });
    }

    /**
     * The same answer for several reports picked in the list. A report the department has already answered is left
     * as it is, so a bulk answer never unlinks a work order.
     */
    public static function notNeededBulk(): BulkAction
    {
        return BulkAction::make('noWorkOrderNeededBulk')
            ->label('No work order needed')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('gray')
            ->modalHeading('No work order needed')
            ->modalDescription('Saved for your department on each selected report it has not answered yet.')
            ->modalSubmitActionLabel('Save')
            ->visible(fn (): bool => self::answersReports())
            ->schema([self::reasonField()])
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data): void {
                $saved = 0;

                foreach ($records as $report) {
                    $isPending = $report->responses()
                        ->where('department_id', self::departmentId())
                        ->where('status', ArrivalReportResponse::PENDING)
                        ->exists();

                    if (! $isPending || ! self::canRespond($report)) {
                        continue;
                    }

                    app(ArrivalReportService::class)->markNotNeeded($report, self::departmentId(), $data['reason'] ?? null, self::user());
                    $saved++;
                }

                $skipped = $records->count() - $saved;

                Notification::make()
                    ->title("Saved for {$saved} ".str('report')->plural($saved))
                    ->body($skipped === 0 ? null : "{$skipped} left as before: already answered.")
                    ->success()
                    ->send();
            });
    }

    private static function reasonField(): Textarea
    {
        return Textarea::make('reason')->label('Why is no work order needed?')->rows(3)->maxLength(1000);
    }

    /** A manager of a maintenance department: someone who can have reports to answer. */
    private static function answersReports(): bool
    {
        $user = Auth::user();

        return $user !== null
            && $user->can('Respond:ArrivalReportResource')
            && app(ArrivalReportService::class)->isMaintenanceDepartment($user->user_dep_id === null ? null : (int) $user->user_dep_id);
    }

    private static function canRespond(ArrivalReport $report): bool
    {
        // Checked here too: a super admin passes the policy, but an information only report has nothing to answer.
        return $report->needs_work_order && (Auth::user()?->can('respond', $report) ?? false);
    }

    private static function departmentId(): int
    {
        return (int) self::user()->user_dep_id;
    }

    private static function user(): AppUser
    {
        /** @var AppUser */
        return Auth::user();
    }

    /**
     * @return array<int, string> work order id => label
     */
    private static function linkableWorkOrders(ArrivalReport $report): array
    {
        return WorkOrder::query()
            ->where('wo_eqm_id', $report->asset_id)
            ->where('wo_dep_id', self::departmentId())
            ->whereNotIn('wo_status_id', ArrivalReportService::ENDED_WORK_ORDER_STATUSES)
            ->where(fn (Builder $query) => $query->whereNull('wo_arrival_report_id')->orWhere('wo_arrival_report_id', $report->getKey()))
            ->latest('wo_created_dt')
            ->limit(100)
            ->get()
            ->mapWithKeys(fn (WorkOrder $workOrder): array => [$workOrder->wo_id => trim($workOrder->wo_no.' — '.($workOrder->wo_title ?: str($workOrder->wo_desc)->limit(50)))])
            ->all();
    }
}
