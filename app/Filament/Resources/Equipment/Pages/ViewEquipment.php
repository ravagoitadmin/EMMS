<?php

namespace App\Filament\Resources\Equipment\Pages;

use App\Enums\LifecycleStatus;
use App\Filament\Concerns\HasDetailsTab;
use App\Filament\Concerns\HasRecordNavigation;
use App\Filament\Resources\Equipment\Actions\TripInActions;
use App\Filament\Resources\Equipment\Actions\TripOutActions;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Filament\Resources\Lessees\LesseeResource;
use App\Models\Action as ModelsAction;
use App\Models\AssetType;
use App\Models\Equipment;
use App\Models\Lessee;
use App\Support\Activity\AccessoryAllocationLog;
use CodeWithDennis\FilamentSelectTree\SelectTree;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ViewEquipment extends ViewRecord
{
    use HasDetailsTab;
    use HasRecordNavigation;

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        return array_merge(parent::getListeners(), [
            'equipment-tags-updated' => '$refresh',
        ]);
    }

    protected static string $resource = EquipmentResource::class;

    public function getSubheading(): ?string
    {
        $record = $this->getRecord();
        $lifecycleStatus = 'Lifecycle status: '.($record->lifecycleStatus?->status_title ?? 'Unknown status');

        if (! EquipmentResource::canViewLocation()) {
            return $lifecycleStatus;
        }

        $location = $record->effectiveLocation()?->full_path ?? 'No location';

        if ($record->isAllocatedAccessory()) {
            $location .= " (via {$record->parent?->eqm_name})";
        }

        return "Location: {$location} | {$lifecycleStatus}";
    }

    /**
     * The equipment an accessory can be allocated to, listed by asset code so it can be found by code or name.
     *
     * @return array<int, string>
     */
    public static function allocationTargetOptions(): array
    {
        return Equipment::query()
            ->where('asset_type_id', AssetType::equipmentId())
            ->inService()
            ->orderBy('eqm_prc_code')
            ->orderBy('eqm_name')
            ->get(['eqm_id', 'eqm_name', 'eqm_prc_code'])
            ->mapWithKeys(fn (Equipment $equipment): array => [$equipment->eqm_id => $equipment->assetCodeAndName()])
            ->all();
    }

    protected function getHeaderActions(): array
    {
        $record = $this->getRecord();

        $headerActions = [];

        // A Disposed asset is final: it keeps its history but gets no lifecycle actions. A Retired one can be put back in service.
        if (! $record->isDisposed()) {
            $allocateActionModel = ModelsAction::where('a_id', LifecycleStatus::Allocated->actionId())->firstOrFail();
            $deployActionModel = ModelsAction::where('a_id', LifecycleStatus::Deployed->actionId())->firstOrFail();
            $setIdleActionModel = ModelsAction::where('a_id', LifecycleStatus::Idle->actionId())->firstOrFail();
            $setUnderMaintenanceActionModel = ModelsAction::where('a_id', LifecycleStatus::UnderMaintenance->actionId())->firstOrFail();
            $retireActionModel = ModelsAction::where('a_id', LifecycleStatus::Retired->actionId())->firstOrFail();
            $disposeActionModel = ModelsAction::where('a_id', LifecycleStatus::Disposed->actionId())->firstOrFail();

            // A unit in Trip Out / Trip In waits for the asset team: shown as buttons so it is not missed.
            $headerActions[] = TripOutActions::verify();
            $headerActions[] = TripOutActions::reject();
            $headerActions[] = TripInActions::verify();
            $headerActions[] = TripInActions::reject();

            $headerActions[] = ActionGroup::make([
                Action::make('allocate')
                    ->label($allocateActionModel->a_present_tense)
                    ->icon($allocateActionModel->a_icon)
                    ->color('primary')
                    ->visible(fn () => Auth::user()->can('allocate', $record))
                    ->modalHeading("Mark as {$allocateActionModel->a_present_tense}")
                    ->modalIcon($allocateActionModel->a_icon)
                    ->modalWidth('md')
                    ->modalSubmitActionLabel('Submit')
                    ->schema([
                        Select::make('allocate_to_equipment_id')
                            ->label('Allocate To Equipment')
                            ->options(fn (): array => static::allocationTargetOptions())
                            ->searchable()
                            ->preload()
                            ->required(),

                        Textarea::make('remarks')
                            ->label('Remarks')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->action(fn (array $data) => $this->saveLifecycleTransition($allocateActionModel, LifecycleStatus::Allocated->value, $data)),

                Action::make('deploy')
                    ->label($deployActionModel->a_present_tense)
                    ->icon($deployActionModel->a_icon)
                    ->color('primary')
                    ->visible(fn () => Auth::user()->can('deploy', $record))
                    ->modalHeading("Mark as {$deployActionModel->a_present_tense}")
                    ->modalIcon($deployActionModel->a_icon)
                    ->modalWidth('md')
                    ->modalSubmitActionLabel('Submit')
                    ->schema([
                        Select::make('lessee_id')
                            ->label('Lessee')
                            ->options(fn (): array => Lessee::query()->where('is_active', true)->orderBy('company_name')->pluck('company_name', 'id')->all())
                            ->searchable()
                            ->preload()
                            // A service vehicle has no lessee; only equipment is leased out.
                            ->visible(fn (): bool => ! $record->isServiceVehicle())
                            ->required()
                            ->createOptionForm(LesseeResource::fields())
                            ->createOptionUsing(fn (array $data): int => Lessee::query()->create($data)->getKey())
                            ->createOptionAction(fn (Action $action) => $action->visible(fn (): bool => Auth::user()->can('create', Lessee::class))),

                        SelectTree::make('location_id')
                            ->label('Deployed to')
                            ->withCount()
                            ->searchable()
                            ->enableBranchNode()
                            // Not prefilled: deploying moves the asset to a site, so the user picks where it goes
                            // (a prefilled yard would be submitted as the site with one click).
                            ->required()
                            ->relationship('location', 'name', 'parent_id'),

                        Textarea::make('remarks')
                            ->label('Remarks')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->action(fn (array $data) => $this->saveLifecycleTransition($deployActionModel, LifecycleStatus::Deployed->value, $data)),

                Action::make('setToIdle')
                    ->label($setIdleActionModel->a_present_tense)
                    ->icon($setIdleActionModel->a_icon)
                    ->color('success')
                    ->visible(fn () => Auth::user()->can('setToIdle', $record))
                    ->modalHeading("Mark as {$setIdleActionModel->a_present_tense}")
                    ->modalIcon($setIdleActionModel->a_icon)
                    ->modalWidth('md')
                    ->modalSubmitActionLabel('Submit')
                    ->schema([
                        SelectTree::make('location_id')
                            ->label('Location')
                            ->withCount()
                            ->searchable()
                            ->enableBranchNode()
                            // Prefilled with where it is now; required so every available asset can be found.
                            ->default(fn () => $this->record->effectiveLocation()?->getKey())
                            ->required()
                            ->relationship('location', 'name', 'parent_id'),

                        Textarea::make('remarks')
                            ->label('Remarks')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->action(fn (array $data) => $this->saveLifecycleTransition($setIdleActionModel, LifecycleStatus::Idle->value, $data)),

                Action::make('setToMaintenance')
                    ->label($setUnderMaintenanceActionModel->a_present_tense)
                    ->icon($setUnderMaintenanceActionModel->a_icon)
                    ->color('warning')
                    ->visible(fn () => Auth::user()->can('setToMaintenance', $record))
                    ->modalHeading("Mark as {$setUnderMaintenanceActionModel->a_present_tense}")
                    ->modalIcon($setUnderMaintenanceActionModel->a_icon)
                    ->modalWidth('md')
                    ->modalSubmitActionLabel('Submit')
                    ->schema([
                        SelectTree::make('location_id')
                            ->label('Location')
                            ->withCount()
                            ->searchable()
                            ->enableBranchNode()
                            // Prefilled with where it is now; required so the technicians know where it is.
                            ->default(fn () => $this->record->effectiveLocation()?->getKey())
                            ->required()
                            ->relationship('location', 'name', 'parent_id'),

                        Textarea::make('remarks')
                            ->label('Remarks')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->action(fn (array $data) => $this->saveLifecycleTransition($setUnderMaintenanceActionModel, LifecycleStatus::UnderMaintenance->value, $data)),

                Action::make('retire')
                    ->label($retireActionModel->a_present_tense)
                    ->icon($retireActionModel->a_icon)
                    ->color('gray')
                    ->visible(fn () => Auth::user()->can('retire', $record))
                    ->modalHeading("Mark as {$retireActionModel->a_past_tense}")
                    ->modalDescription('A retired asset gets no new work orders, trips or maintenance reminders. It can be put back in service later, so say where it is stored.')
                    ->modalIcon($retireActionModel->a_icon)
                    ->modalWidth('md')
                    ->modalSubmitActionLabel('Retire')
                    ->schema([
                        SelectTree::make('location_id')
                            ->label('Stored at')
                            ->withCount()
                            ->searchable()
                            ->enableBranchNode()
                            // Where it is now (an allocated accessory: its equipment's location); change it if it moves.
                            ->default(fn () => $this->record->effectiveLocation()?->getKey())
                            ->required()
                            ->relationship('location', 'name', 'parent_id'),

                        Textarea::make('remarks')
                            ->label('Remarks')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->action(fn (array $data) => $this->saveOutOfServiceTransition($retireActionModel, LifecycleStatus::Retired, $data)),

                Action::make('dispose')
                    ->label($disposeActionModel->a_present_tense)
                    ->icon($disposeActionModel->a_icon)
                    ->color('danger')
                    ->visible(fn () => Auth::user()->can('dispose', $record))
                    ->modalHeading("Mark as {$disposeActionModel->a_past_tense}")
                    ->modalDescription('Use this when the asset is sold, scrapped or written off. Its location is cleared (the log keeps where it was). This cannot be undone: a disposed asset keeps its history but gets no more actions.')
                    ->modalIcon($disposeActionModel->a_icon)
                    ->modalIconColor('danger')
                    ->modalWidth('md')
                    ->modalSubmitActionLabel('Dispose')
                    ->schema([
                        Textarea::make('remarks')
                            ->label('Reason')
                            ->helperText('For example: sold to …, scrapped, written off.')
                            ->required()
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->action(fn (array $data) => $this->saveOutOfServiceTransition($disposeActionModel, LifecycleStatus::Disposed, $data)),
            ])
                ->label('More actions')
                ->button()
                ->color('gray');
        }

        $headerActions[] = EditAction::make();

        return $headerActions;
    }

    /**
     * Retire or dispose the asset. Equipment that still has accessories allocated to it is refused, so no accessory
     * is left on an asset that is out of service.
     *
     * @param  array<string, mixed>  $data
     */
    protected function saveOutOfServiceTransition(ModelsAction $action, LifecycleStatus $status, array $data): void
    {
        $allocated = $this->record->accessories()->count();

        if ($allocated > 0) {
            Notification::make()
                ->title('Unallocate its accessories first')
                ->body("{$allocated} accessory(ies) are still allocated to this equipment. Unallocate them in the Accessories tab, then try again.")
                ->warning()
                ->send();

            return;
        }

        $this->saveLifecycleTransition($action, $status->value, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function saveLifecycleTransition(ModelsAction $action, string $newStatusId, array $data): void
    {
        try {
            DB::transaction(function () use ($action, $newStatusId, $data) {
                /*
                * Lock the equipment row so another lifecycle
                * action cannot modify it simultaneously.
                */
                $record = Equipment::query()
                    ->lockForUpdate()
                    ->findOrFail($this->record->getKey());

                // Another user may have changed the asset after this request began: if the action was allowed on the record as loaded
                // but is not any more on the locked, saved one, stop.
                $ability = ['alc' => 'allocate', 'dep' => 'deploy', 'sidle' => 'setToIdle', 'smt' => 'setToMaintenance', 'retire' => 'retire', 'dispose' => 'dispose'][$action->a_id] ?? null;

                if ($ability && auth()->user()->can($ability, $this->record) && ! auth()->user()->can($ability, $record)) {
                    throw new \DomainException('stale');
                }

                $formerParentId = $record->parent_id;
                $formerLocationId = $record->effectiveLocation()?->getKey();

                $record->update([
                    'lifecycle_status_id' => $newStatusId,
                    'location_id' => match ($action->a_id) {
                        'alc' => null,
                        'dep', 'sidle', 'smt' => $data['location_id'] ?? $record->location_id,
                        // Where the retired asset is stored (the form defaults to where it is now).
                        'retire' => $data['location_id'] ?? $formerLocationId,
                        // A disposed asset is no longer the company's: it is in no yard or site any more.
                        'dispose' => null,
                        default => $record->location_id,
                    },
                    'parent_id' => match ($action->a_id) {
                        'alc' => $data['allocate_to_equipment_id'] ?? null,
                        'sidle', 'smt', 'retire', 'dispose' => null,
                        default => $record->parent_id,
                    },
                ]);

                // Allocating to, or unallocating from, an equipment unit is recorded in the activity log by name.
                if ((int) $formerParentId !== (int) $record->parent_id) {
                    $record->parent_id
                        ? AccessoryAllocationLog::allocated($record, Equipment::query()->findOrFail($record->parent_id))
                        : AccessoryAllocationLog::unallocated($record, Equipment::query()->findOrFail($formerParentId));
                }

                $record->lifecycleLogs()->create([
                    'asset_id' => $record->eqm_id,
                    'action_id' => $action->a_id,
                    'status_id' => $newStatusId,
                    // For a disposal, the location it was at when it left (kept by name too).
                    'deploy_to_loc_id' => $data['location_id'] ?? ($action->a_id === 'dispose' ? $formerLocationId : null),
                    'lessee_id' => $data['lessee_id'] ?? null,
                    'allocate_to_equipment_id' => $data['allocate_to_equipment_id'] ?? null,
                    'remarks' => $data['remarks'] ?? null,
                    'performed_by' => auth()->id(),
                    'logged_at' => now(),
                ]);

                activity()
                    ->performedOn($record)
                    ->withProperties([
                        'action_id' => $action->a_id,
                        'status_id' => $newStatusId,
                        'location_id' => $data['location_id'] ?? null,
                        'lessee_id' => $data['lessee_id'] ?? null,
                        'allocate_to_equipment_id' => $data['allocate_to_equipment_id'] ?? null,
                        'remarks' => $data['remarks'] ?? null,
                    ])
                    ->log("Marked as {$action->a_present_tense}");
            });

            // $this->record->refresh();

            $this->redirect(EquipmentResource::getUrl('view', ['record' => $this->record->eqm_id]), navigate: true);

            Notification::make()
                ->title("Marked as {$action->a_present_tense}")
                ->success()
                ->send();
        } catch (\DomainException) {
            Notification::make()
                ->title('This asset was changed by someone else')
                ->body('That action is no longer allowed for its current status. The page was refreshed; please check and try again.')
                ->warning()
                ->send();

            $this->redirect(EquipmentResource::getUrl('view', ['record' => $this->record->eqm_id]), navigate: true);
        } catch (\Throwable $e) {
            report($e);

            Notification::make()
                ->title('Something went wrong')
                ->body('The lifecycle action could not be completed. Please try again.')
                ->danger()
                ->send();
        }
    }
}
