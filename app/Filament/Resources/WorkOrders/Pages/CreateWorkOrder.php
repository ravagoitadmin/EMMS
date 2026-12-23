<?php

namespace App\Filament\Resources\WorkOrders\Pages;

use App\Filament\Resources\WorkOrders\WorkOrderResource;
use App\Filament\Support\WorkOrderFields;
use App\Mail\WorkOrderAssignedMail;
use App\Mail\WorkOrderConfirmationMail;
use App\Models\AppUser;
use App\Models\ArrivalReport;
use App\Models\WorkOrder;
use App\Models\WorkOrderLog;
use App\Services\ArrivalReports\ArrivalReportService;
use App\Support\UserFacingError;
use Filament\Actions\Action as ActionsAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Attributes\Url;

class CreateWorkOrder extends CreateRecord
{
    protected static string $resource = WorkOrderResource::class;

    protected static bool $canCreateAnother = false;

    /** Set when the work order is made from an arrival report ("Create work order" on the report). */
    #[Url(as: 'arrival_report')]
    public ?int $arrivalReportId = null;

    /**
     * The arrival report this work order answers, only if the person may answer it.
     */
    public function arrivalReport(): ?ArrivalReport
    {
        if ($this->arrivalReportId === null) {
            return null;
        }

        $report = ArrivalReport::query()->with('asset')->find($this->arrivalReportId);

        return $report !== null && $report->needs_work_order && (auth()->user()?->can('respond', $report) ?? false) ? $report : null;
    }

    protected function fillForm(): void
    {
        $this->callHook('beforeFill');

        $report = $this->arrivalReport();

        // A mechanical manager starts with Mechanical and an electrical one with Electrical (a super admin picks the
        // department first, and the type follows it).
        $this->form->fill([
            'wo_work_type' => auth()->user()->hasRole('super_admin') ? null : WorkOrderFields::defaultWorkType(auth()->user()->user_dep_id),
        ] + ($report === null ? [] : [
            'wo_eqm_id' => $report->asset_id,
            'wo_desc' => $this->describe($report),
        ]));

        $this->callHook('afterFill');
    }

    /**
     * The problem text the work order starts with, from what the operator reported.
     */
    private function describe(ArrivalReport $report): string
    {
        return collect([
            'Arrival report'.($report->arrived_at ? ' ('.$report->arrived_at->format('M d, Y').')' : '').($report->operator_name ? ", operator/driver {$report->operator_name}" : '').':',
            filled($report->problem_during_operation) ? "1) Problem during operation: {$report->problem_during_operation}" : null,
            filled($report->problem_during_travel) ? "2) Problem during travel: {$report->problem_during_travel}" : null,
            filled($report->damages) ? "3) Damages: {$report->damages}" : null,
        ])->filter()->implode("\n");
    }

    protected function getCreateFormAction(): ActionsAction
    {
        return parent::getCreateFormAction()
            ->label('Submit');
    }

    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data) {
            try {
                $now = now();

                if (! auth()->user()->hasRole('super_admin')) {
                    $data['wo_dep_id'] = auth()->user()->user_dep_id;
                }

                $report = $this->arrivalReport();

                if ($report !== null) {
                    $data['wo_eqm_id'] = $report->asset_id;
                }

                $data['wo_requested_dt'] = WorkOrder::requestedAt($data['wo_requested_dt'] ?? null, $now);
                $data['wo_no'] = WorkOrder::nextNumber($data['wo_dep_id'], $data['wo_requested_dt']);
                $data['wo_status_id'] = 'inprog';
                $data['wo_created_by'] = auth()->id();
                $data['wo_created_dt'] = $now;

                $workOrder = parent::handleRecordCreation($data);

                if ($report !== null) {
                    app(ArrivalReportService::class)->recordCreatedWorkOrder($report, $workOrder, auth()->user());
                }

                WorkOrderLog::create([
                    'wol_wo_id' => $workOrder->wo_id,
                    'wol_a_id' => 'create',
                    'wol_status_id' => 'inprog',
                    'wol_a_log' => DB::table('actions')->where('a_id', 'create')->value('a_past_tense'),
                    'wol_status_log' => DB::table('statuses')->where('status_id', 'inprog')->value('status_title'),
                    'wol_by' => auth()->id(),
                    'wol_dt' => $now,
                ]);

                return $workOrder;
            } catch (\Throwable $e) {
                // Transaction will auto-rollback after exception is re-thrown
                Notification::make()
                    ->title('Failed to create work order.')
                    ->body(UserFacingError::from($e))
                    ->danger()
                    ->send();

                throw $e; // re-throw so DB::transaction rolls back
            }
        });
    }

    protected function afterCreate(): void
    {
        $workOrder = $this->getRecord();
        $workOrder->load(['workers', 'priority', 'createdBy']);

        // Notify managers
        $managerEmails = AppUser::whereHas('roles', fn ($q) => $q->where('name', 'manager'))
            ->where('user_dep_id', $workOrder->wo_dep_id)
            ->where('is_active', true)
            ->whereNotNull('user_email')
            ->pluck('user_email')
            ->unique()
            ->all();

        if (! empty($managerEmails)) {
            Mail::to($managerEmails)
                ->queue(new WorkOrderConfirmationMail($workOrder));
        }

        // Notify each assigned technician
        $workerEmails = $workOrder->workers
            ->where('is_active', true)
            ->pluck('user_email')
            ->filter()
            ->unique()
            ->all();

        if (! empty($workerEmails)) {
            $primaryWorker = array_shift($workerEmails); // Removes 1st technician for To:
            $ccRecipients = array_merge($managerEmails, $workerEmails);

            Mail::to($primaryWorker)
                ->cc($ccRecipients)
                ->queue(new WorkOrderAssignedMail($workOrder));
        }
    }
}
