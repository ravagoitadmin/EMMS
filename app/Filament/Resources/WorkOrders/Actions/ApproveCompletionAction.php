<?php

namespace App\Filament\Resources\WorkOrders\Actions;

use App\Filament\Support\WorkOrderFields;
use App\Mail\WorkOrderApprovalMail;
use App\Models\Action as ModelsAction;
use App\Models\MaintenanceTask;
use App\Models\MaintenanceTaskLog;
use App\Models\Status;
use App\Models\WorkOrder;
use App\Models\WorkOrderLog;
use App\Support\UserFacingError;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Component as LivewireComponent;

/**
 * The manager's one way to approve submitted work. The technician's answers are read first; switching on "Correct the
 * answers" lets the manager fix them while approving, and what the technician wrote stays on record.
 */
class ApproveCompletionAction
{
    /**
     * @param  class-string  $resource  The work order resource of the page, whose view page is shown again afterwards.
     */
    public static function make(string $resource): Action
    {
        return Action::make('approve')
            ->label('Review & Approve')
            ->visible(fn (WorkOrder $record): bool => Auth::user()->can('approveCompletion', $record))
            ->icon('heroicon-o-check-badge')
            ->color('success')
            ->modalHeading('Review & Approve')
            ->modalSubmitActionLabel('Approve & Complete')
            ->modalWidth(Width::TwoExtraLarge)
            ->closeModalByClickingAway(false)
            ->modalCloseButton(false)
            ->fillForm(fn (WorkOrder $record): array => [
                'correct_answers' => false,
                'correction' => WorkOrderFields::completionValues($record),
            ])
            ->schema(fn (WorkOrder $record): array => [
                WorkOrderFields::completionSection()
                    ->columnSpanFull()
                    ->hidden(fn (Get $get): bool => (bool) $get('correct_answers')),
                Toggle::make('correct_answers')
                    ->label('Correct the answers')
                    ->helperText('Switch on to fix what the technician wrote. Their answers stay on record.')
                    ->live(),
                Group::make(WorkOrderFields::completionFields($record->wo_dep_id, $record->wo_failure_codes ?? [], inEnglish: true))
                    ->statePath('correction')
                    ->visible(fn (Get $get): bool => (bool) $get('correct_answers')),
                Textarea::make('correction_reason')
                    ->label('Reason for the Correction')
                    ->helperText('Needed when you change an answer.')
                    ->visible(fn (Get $get): bool => (bool) $get('correct_answers'))
                    ->required(fn (Get $get): bool => WorkOrderFields::completionChanges($record, $get('correction') ?? []) !== [])
                    ->rows(2),
                Textarea::make('wol_note')
                    ->label('Note')
                    ->rows(3),
            ])
            ->action(function (array $data, WorkOrder $record, LivewireComponent $livewire) use ($resource): void {
                try {
                    static::approve($record, $data);

                    $record->refresh()->load(['workers', 'createdBy', 'priority']);
                    static::sendMail($record, $data['wol_note'] ?? null);

                    Notification::make()
                        ->title('Approved. The work order is completed.')
                        ->success()
                        ->send();

                    $livewire->redirect($resource::getUrl('view', ['record' => $record->wo_id]), navigate: true);
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title('Could not approve the completion.')
                        ->body(UserFacingError::from($e))
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function approve(WorkOrder $record, array $data): void
    {
        DB::transaction(function () use ($record, $data): void {
            $now = now();

            $workOrder = WorkOrder::where('wo_id', $record->wo_id)
                ->lockForUpdate()
                ->first();

            if ($workOrder->wo_status_id !== 'pca') {
                throw new \Exception('This work order is not waiting for the manager\'s approval.');
            }

            $action = ModelsAction::find('approve');
            $status = Status::find('cmp');

            $changes = empty($data['correct_answers']) ? [] : WorkOrderFields::completionChanges($workOrder, $data['correction']);
            $corrected = $changes === [] ? [] : [
                ...Arr::except(WorkOrderFields::completionAttributes($data['correction']), 'wo_completion_attachments'),
                'wo_completion_corrections' => [
                    'by_name' => Auth::user()->full_name,
                    'reason' => $data['correction_reason'],
                    'changes' => $changes,
                ],
            ];

            WorkOrderLog::create([
                'wol_wo_id' => $workOrder->wo_id,
                'wol_a_id' => $action->a_id,
                'wol_status_id' => $status->status_id,
                'wol_a_log' => $changes === [] ? $action->a_past_tense : 'Approved with Corrections',
                'wol_status_log' => $status->status_title,
                'wol_note' => $data['wol_note'] ?? null,
                'wol_by' => Auth::id(),
                'wol_dt' => $now,
            ]);

            if ($workOrder->wo_mt_id) {
                static::closeMaintenanceTask($workOrder, $action, $status);
            }

            $workOrder->update([
                ...$corrected,
                'wo_status_id' => $status->status_id,
                'wo_closed_dt' => $now,
            ]);

            activity()
                ->performedOn($workOrder)
                ->useLog('WorkOrder')
                ->event($action->a_id)
                ->withProperties([
                    'action_id' => $action->a_id,
                    'status_id' => $status->status_id,
                    'note' => $data['wol_note'] ?? null,
                    'corrections' => $changes,
                ])
                ->log($action->a_past_tense);
        });
    }

    private static function closeMaintenanceTask(WorkOrder $workOrder, ModelsAction $action, Status $status): void
    {
        $maintenanceTask = MaintenanceTask::where('mt_id', $workOrder->wo_mt_id)
            ->lockForUpdate()
            ->first();

        if (! $maintenanceTask) {
            return;
        }

        $maintenanceTask->update([
            'mt_status_id' => $status->status_id,
        ]);

        MaintenanceTaskLog::create([
            'mtl_mt_id' => $maintenanceTask->mt_id,
            'mtl_status_id' => $status->status_id,
            'mtl_due_dt' => $maintenanceTask->mt_due_dt,
            'mtl_last_act_made' => $action->a_id,
            'mtl_wo_id' => $workOrder->wo_id,
            'mtl_remarks' => 'Completion approved by manager.',
            'mtl_by' => Auth::id(),
            'mtl_dt' => now(),
        ]);
    }

    /** The manager gets a confirmation, and every assigned technician is told. */
    private static function sendMail(WorkOrder $record, ?string $note): void
    {
        $approver = Auth::user();

        Mail::to($approver->user_email)
            ->queue(new WorkOrderApprovalMail(
                workOrder: $record,
                approver: $approver,
                note: $note,
                recipientType: 'manager',
            ));

        foreach ($record->workers as $technician) {
            if ($technician->is_active && $technician->user_email) {
                Mail::to($technician->user_email)
                    ->queue(new WorkOrderApprovalMail(
                        workOrder: $record,
                        approver: $approver,
                        note: $note,
                        recipientType: 'technician',
                    ));
            }
        }
    }
}
