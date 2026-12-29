<?php

namespace App\Filament\Resources\TechnicianWorkOrders\Pages;

use App\Filament\Concerns\HasDetailsTab;
use App\Filament\Concerns\HasRecordNavigation;
use App\Filament\Concerns\RefreshesWorkOrderPage;
use App\Filament\Concerns\ShowsStatusUnderHeading;
use App\Filament\Resources\TechnicianWorkOrders\RelationManagers\LogsRelationManager;
use App\Filament\Resources\TechnicianWorkOrders\RelationManagers\LogUpdatesRelationManager;
use App\Filament\Resources\TechnicianWorkOrders\RelationManagers\ReportSubmissionsRelationManager;
use App\Filament\Resources\TechnicianWorkOrders\TechnicianWorkOrderResource;
use App\Filament\Support\WorkOrderFields;
use App\Mail\WorkOrderCompletionRequestedMail;
use App\Models\Action as ModelsAction;
use App\Models\AppUser;
use App\Models\ReportSubmission;
use App\Models\Status;
use App\Models\WorkOrder;
use App\Models\WorkOrderLog;
use App\Models\WorkOrderLogUpdate;
use App\Services\WorkOrders\WorkOrderPrintForm;
use App\Services\WorkOrders\WorkOrderThread;
use App\Support\UserFacingError;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class ViewTechnicianWorkOrder extends ViewRecord
{
    use HasDetailsTab;
    use HasRecordNavigation;
    use RefreshesWorkOrderPage;
    use ShowsStatusUnderHeading;

    public function getTitle(): string|Htmlable
    {
        return WorkOrderFields::forReader((string) parent::getTitle(), "Work Order {$this->getRecord()->wo_no}");
    }

    public function getBreadcrumb(): string
    {
        return WorkOrderFields::forReader(parent::getBreadcrumb(), 'Detalye');
    }

    public function getContentTabLabel(): ?string
    {
        return WorkOrderFields::forReader('Details', 'Detalye');
    }

    protected function getActionsMenuLabel(): string
    {
        return WorkOrderFields::forReader('Actions', 'Mga Gagawin');
    }

    protected function getRecordNavigationOrder(): array
    {
        return ['wo_requested_dt', 'desc'];
    }

    protected static string $resource = TechnicianWorkOrderResource::class;

    public function getRelationManagers(): array
    {
        return [
            LogUpdatesRelationManager::class,
            ReportSubmissionsRelationManager::class,
            LogsRelationManager::class,
        ];
    }

    /**
     * Keeps the answers of the open "Submit Completed Work" form, however few, to be finished later. Nothing is
     * required yet and nothing is sent; only the photos are checked, because they are stored right away.
     */
    public function saveCompletionDraft(): void
    {
        $form = $this->getSchema('mountedActionSchema0');
        $photos = $form->getFlatFields()['wo_completion_attachments'];
        $photosPath = $photos->getStatePath();

        $this->validate(
            array_filter($form->getValidationRules(), fn (string $path): bool => str_starts_with($path, $photosPath), ARRAY_FILTER_USE_KEY),
            $form->getValidationMessages(),
            $form->getValidationAttributes(),
        );

        if (! $this->record->refresh()->isBeingWorkedOn()) {
            Notification::make()->title('Hindi na na-save: hindi na bukas ang work order na ito.')->danger()->send();

            return;
        }

        $photos->saveUploadedFiles();

        $this->record->update(['wo_completion_draft' => $form->getStateSnapshot()]);

        Notification::make()
            ->title('Na-save ang draft.')
            ->body('Hindi pa ito naipapadala. Puwede mong ituloy mamaya.')
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->label(WorkOrderFields::forReader('Edit', 'I-edit')),
            Action::make('previewReport')
                ->label(WorkOrderFields::forReader('Preview Report', 'Tingnan ang Report'))
                ->visible(fn () => Auth::user()->can('previewReport', $this->record))
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->modalHeading('Report ng Work Order')
                ->modalWidth(Width::FourExtraLarge)
                ->modalContent(fn (WorkOrder $record) => view('filament.work-orders.report-preview', [
                    'html' => app(WorkOrderPrintForm::class)->previewHtml($record),
                ]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Isara'),
            WorkOrderFields::tagalogModal(Action::make('addUpdate'), 'Magdagdag ng Update sa Trabaho')
                ->label(WorkOrderFields::forReader('Add Progress Update', 'Magdagdag ng Update'))
                ->visible(fn () => Auth::user()->can('addUpdate', $this->record))
                ->icon('heroicon-o-chat-bubble-left-ellipsis')
                ->color('info')
                ->modalWidth(Width::TwoExtraLarge)
                ->closeModalByClickingAway(false)
                ->modalCloseButton(false)
                ->schema([
                    WorkOrderFields::tagalogUpdateNote(),
                    WorkOrderFields::tagalogAttachments(),
                ])
                ->action(function (array $data, WorkOrder $record) {
                    try {
                        DB::transaction(function () use ($data, $record) {
                            $workOrder = WorkOrder::where('wo_id', $record->wo_id)
                                ->lockForUpdate()
                                ->first();

                            if (! $workOrder->isBeingWorkedOn()) {
                                throw new \Exception('This work order is no longer open for updates.');
                            }
                            $update = WorkOrderLogUpdate::create([
                                'wolu_wo_id' => $record->wo_id,
                                'wolu_update_note' => $data['wolu_update_note'],
                                'wolu_attachments' => $data['wolu_attachments'] ?? null,
                                'wolu_by' => auth()->id(),
                                'wolu_dt' => now(),
                            ]);

                            // Sent once the transaction commits.
                            $recipients = app(WorkOrderThread::class)->share($update);

                            Notification::make()
                                ->title('Progress update added.')
                                ->body($recipients->isEmpty() ? null : 'Emailed to '.WorkOrderThread::names($recipients).'.')
                                ->success()
                                ->send();

                            $this->js('Livewire.dispatch("refreshLogsRelationManager")');
                        });
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Failed to add update.')
                            ->body(UserFacingError::from($e))
                            ->danger()
                            ->send();
                    }
                }),
            WorkOrderFields::tagalogModal(Action::make('addReport'), 'Magdagdag ng Daily Work Report')
                ->label(WorkOrderFields::forReader('Add Daily Work Report', 'Magdagdag ng Daily Report'))
                ->visible(fn () => Auth::user()->can('addReport', $this->record))
                ->icon('heroicon-o-document-text')
                ->color('success')
                ->modalWidth(Width::Large)
                ->closeModalByClickingAway(false)
                ->modalCloseButton(false)
                ->schema([
                    DatePicker::make('rs_work_date')
                        ->label('Petsa ng Trabaho')
                        ->required()
                        ->validationMessages([
                            ...WorkOrderFields::TAGALOG_REQUIRED,
                            'after_or_equal' => 'Hindi puwedeng bago ang petsa ng request.',
                            'before_or_equal' => 'Hindi puwedeng lampas sa araw na ito.',
                        ])
                        ->live(onBlur: false)
                        ->default(today())
                        // Work may start from when it was requested, which can be before it was entered.
                        ->minDate(fn () => ($this->record->wo_requested_dt ?? $this->record->wo_created_dt)->toDateString())
                        ->maxDate(today())
                        ->hint(function (Get $get) {
                            if (! $get('rs_work_date')) {
                                return null;
                            }

                            $exists = ReportSubmission::where('rs_wo_id', $this->record->wo_id)
                                ->whereDate('rs_work_date', $get('rs_work_date'))
                                ->exists();

                            return $exists ? 'May report na sa petsang ito.' : null;
                        })
                        ->hintColor('warning'),
                    WorkOrderFields::tagalogSelect(Select::make('rs_worker_ids'))
                        ->label('Mga naka-assign na technician')
                        ->options(function (Get $get) {
                            return AppUser::whereHas('roles', fn ($q) => $q->where('name', 'technician'))
                                ->where('user_dep_id', auth()->user()->user_dep_id)
                                ->where('is_active', true)
                                ->get()
                                ->mapWithKeys(fn ($user) => [
                                    $user->user_id => "{$user->user_fname} {$user->user_lname}",
                                ]);
                        })
                        ->multiple()
                        ->required()
                        ->validationMessages(WorkOrderFields::TAGALOG_REQUIRED)
                        ->searchable()
                        ->preload()
                        ->native(false),
                ])
                ->action(function (array $data, WorkOrder $record) {
                    try {
                        DB::transaction(function () use ($data, $record) {
                            $workOrder = WorkOrder::where('wo_id', $record->wo_id)
                                ->lockForUpdate()
                                ->first();

                            if (! $workOrder->isBeingWorkedOn()) {
                                throw new \Exception('This work order is no longer open for reports.');
                            }

                            $report = ReportSubmission::create([
                                'rs_wo_id' => $record->wo_id,
                                'rs_work_date' => $data['rs_work_date'],
                                'rs_submitted_by' => auth()->id(),
                                'rs_submitted_dt' => now(),
                            ]);

                            $report->workers()->sync($data['rs_worker_ids']);
                            // Whoever worked on it is an assigned technician from now on.
                            $workOrder->workers()->syncWithoutDetaching($data['rs_worker_ids']);
                        });

                        Notification::make()
                            ->title('Report submitted successfully.')
                            ->success()
                            ->send();

                        $this->js('Livewire.dispatch("refreshLogsRelationManager")');
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Failed to submit report.')
                            ->body('Please try again or contact support.'.' '.$e)
                            ->danger()
                            ->send();
                    }
                }),
            WorkOrderFields::tagalogModal(Action::make('requestCompletion'), 'I-submit ang Natapos na Trabaho', 'Ipadala para Aprubahan')
                ->label(WorkOrderFields::forReader('Submit Completed Work', 'I-submit ang Natapos na Trabaho'))
                ->visible(fn () => Auth::user()->can('requestCompletion', $this->record))
                ->icon('heroicon-o-check-circle')
                ->color('warning')
                ->modalWidth(Width::Large)
                ->modalDescription('Sagutan ang natitirang bahagi ng work order. Isang technician lang ang kailangang mag-submit. Aaprubahan ito ng manager o ibabalik sa inyo.')
                ->closeModalByClickingAway(false)
                ->modalCloseButton(false)
                ->badge(fn (): ?string => filled($this->record->wo_completion_draft) ? 'Draft' : null)
                ->fillForm(fn (WorkOrder $record): array => [
                    ...WorkOrderFields::completionValues($record),
                    ...($record->wo_completion_draft ?? []),
                ])
                ->extraModalFooterActions([
                    Action::make('saveCompletionDraft')
                        ->label('I-save muna (Draft)')
                        ->icon('heroicon-o-bookmark')
                        ->color('gray')
                        ->action(fn () => $this->saveCompletionDraft()),
                ])
                ->schema(fn (): array => WorkOrderFields::completionFields($this->record->wo_dep_id, $this->record->wo_failure_codes ?? []))
                ->action(function (array $data, WorkOrder $record) {
                    try {
                        DB::transaction(function () use ($data, $record) {
                            $workOrder = WorkOrder::where('wo_id', $record->wo_id)
                                ->lockForUpdate()
                                ->first();

                            if ($workOrder->wo_status_id === 'pca') {
                                $by = $workOrder->completionRequestedBy?->full_name;

                                throw new \Exception($by ? "Already submitted by {$by}. It is waiting for the manager's approval." : 'Already submitted. It is waiting for the manager\'s approval.');
                            }

                            if (! $workOrder->isBeingWorkedOn()) {
                                throw new \Exception('This work order is not open for completion.');
                            }

                            $action = ModelsAction::find('reqcom');
                            $status = Status::find('pca');

                            WorkOrderLog::create([
                                'wol_wo_id' => $workOrder->wo_id,
                                'wol_a_id' => $action->a_id,
                                'wol_status_id' => $status->status_id,
                                'wol_a_log' => $action->a_past_tense,
                                'wol_status_log' => $status->status_title,
                                'wol_note' => $data['wo_completion_remarks'] ?? null,
                                'wol_by' => auth()->id(),
                                'wol_dt' => now(),
                            ]);

                            $workOrder->update([
                                ...WorkOrderFields::completionAttributes($data),
                                'wo_status_id' => $status->status_id,
                                'wo_completion_draft' => null,
                                'wo_completion_requested_by' => auth()->id(),
                                'wo_completion_requested_dt' => now(),
                            ]);
                        });

                        // Load relationships needed for emails
                        $record->refresh()->load(['workers', 'createdBy', 'priority', 'equipment']);
                        $requestor = auth()->user();
                        $note = $data['wo_completion_remarks'] ?? null;
                        $woUrl = config('app.url').'/technician-work-orders/'.$record->wo_id; // adjust panel path as needed

                        $sharedData = [
                            'workOrder' => $record,
                            'requestor' => $requestor,
                            'note' => $note,
                            'ctaUrl' => $woUrl,
                        ];

                        // 1. Notify requestor — Confirmation
                        Mail::to($requestor->user_email)
                            ->queue((new WorkOrderCompletionRequestedMail($record, $requestor, 'requestor', $note))
                                ->with(array_merge($sharedData, [
                                    'headerColor' => '#16a34a',
                                    'headerSubColor' => '#bbf7d0',
                                    'headerIcon' => '✅',
                                    'headerTitle' => 'Completed Work Submitted',
                                    'headerSubtitle' => 'Your completed work is waiting for the manager\'s approval.',
                                    'bodyMessage' => 'You submitted the completed work for the work order below. The manager will approve it or send it back, and you will get an email either way.',
                                    'ctaLabel' => 'View Work Order',
                                ])));

                        // 2. Notify managers of the same department — Action Required
                        $managers = AppUser::whereHas('roles', fn ($q) => $q->where('name', 'manager'))
                            ->where('user_dep_id', $requestor->user_dep_id)
                            ->where('is_active', true)
                            ->get();

                        foreach ($managers as $manager) {
                            if ($manager->user_email) {
                                Mail::to($manager->user_email)
                                    ->queue((new WorkOrderCompletionRequestedMail($record, $requestor, 'manager', $note))
                                        ->with(array_merge($sharedData, [
                                            'headerColor' => '#d97706',
                                            'headerSubColor' => '#fde68a',
                                            'headerIcon' => '⚠️',
                                            'headerTitle' => 'Please Review Completed Work',
                                            'headerSubtitle' => 'A technician submitted completed work for your approval.',
                                            'bodyMessage' => 'The technician finished the work order below. Please check the details, then approve it or send it back.',
                                            'ctaLabel' => 'Review Work Order',
                                        ])));
                            }
                        }

                        // 3. Notify groupmate technicians — Update
                        $groupmates = $record->workers->where('user_id', '!=', $requestor->user_id);
                        foreach ($groupmates as $technician) {
                            if ($technician->is_active && $technician->user_email) {
                                Mail::to($technician->user_email)
                                    ->queue((new WorkOrderCompletionRequestedMail($record, $requestor, 'technician', $note))
                                        ->with(array_merge($sharedData, [
                                            'headerColor' => '#2563eb',
                                            'headerSubColor' => '#bfdbfe',
                                            'headerIcon' => '📋',
                                            'headerTitle' => 'Work Order Update',
                                            'headerSubtitle' => 'Your teammate submitted the completed work.',
                                            'bodyMessage' => 'Your teammate submitted the completed work for the work order below. You do not need to do anything.',
                                            'ctaLabel' => 'View Work Order',
                                        ])));
                            }
                        }

                        Notification::make()
                            ->title('Sent to the manager for approval.')
                            ->success()
                            ->send();

                        $this->redirect(TechnicianWorkOrderResource::getUrl('view', ['record' => $record->wo_id]), navigate: true);
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Could not submit the completed work.')
                            ->body(UserFacingError::from($e))
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }
}
