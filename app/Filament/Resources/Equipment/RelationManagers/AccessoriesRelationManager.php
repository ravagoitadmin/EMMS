<?php

namespace App\Filament\Resources\Equipment\RelationManagers;

use App\Enums\LifecycleStatus;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Models\Equipment;
use App\Models\LifecycleLog;
use App\Support\Activity\AccessoryAllocationLog;
use Filament\Actions\AssociateAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DissociateAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Facades\LogBatch;

class AccessoriesRelationManager extends RelationManager
{
    protected static string $relationship = 'accessories';

    protected static ?string $inverseRelationship = 'parent';

    protected static ?string $title = 'Accessories';

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        $count = $ownerRecord->accessories()->count();

        return (string) $count;
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Equipment
            && parent::canViewForRecord($ownerRecord, $pageClass)
            && $ownerRecord->isEquipmentAsset();
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('eqm_name')
            ->columns([
                TextColumn::make('eqm_prc_code')
                    ->label('Asset Code')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('eqm_name')
                    ->label('Name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('equipmentModel.eqmm_name')
                    ->label('Model')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->headerActions([
                AssociateAction::make()
                    ->label('Allocate accessory')
                    ->modalHeading('Allocate accessory')
                    // Nothing is allocated to, or from, an asset that is retired or disposed.
                    ->authorize(fn () => $this->getOwnerRecord()->isInService() && (Auth::user()?->can('update', $this->getOwnerRecord()) ?? false))
                    ->modalSubmitActionLabel('Allocate')
                    ->multiple()
                    ->preloadRecordSelect()
                    ->recordSelectSearchColumns(['eqm_name', 'eqm_prc_code'])
                    ->recordTitle(fn (Equipment $record): string => $record->assetCodeAndName())
                    ->recordSelectOptionsQuery(fn (Builder $query): Builder => $query->accessories()->inService()->orderBy('eqm_prc_code'))
                    ->before(function (AssociateAction $action, array $data) {
                        $selectedIds = array_map('strval', (array) ($data['recordId'] ?? []));
                        $ownerRecord = $this->getOwnerRecord();

                        if (empty($selectedIds)) {
                            return;
                        }

                        // Several accessories allocated at once are grouped as one bulk action in the activity log.
                        if (count($selectedIds) > 1 && ! LogBatch::isOpen()) {
                            LogBatch::startBatch();
                        }

                        // 1. Every submitted record must pass the accessories scope
                        $validCount = Equipment::query()
                            ->accessories()
                            ->inService()
                            ->whereIn('eqm_id', $selectedIds)
                            ->count();

                        if ($validCount !== count($selectedIds)) {
                            throw ValidationException::withMessages([
                                'recordId' => 'One or more selected records are not an accessory in service (retired and disposed accessories cannot be allocated).',
                            ]);
                        }

                        // 2. Prevent self-association (equipping an asset to itself)
                        if (in_array((string) $ownerRecord->getKey(), $selectedIds, true)) {
                            throw ValidationException::withMessages([
                                'recordId' => 'An asset cannot be associated with itself as an accessory.',
                            ]);
                        }

                        // 3. Prevent re-associating an accessory already assigned to another asset
                        $alreadyAssigned = Equipment::query()
                            ->whereIn('eqm_id', $selectedIds)
                            ->whereNotNull('parent_id')
                            ->where('parent_id', '!=', $ownerRecord->getKey())
                            ->pluck('eqm_name');

                        if ($alreadyAssigned->isNotEmpty()) {
                            throw ValidationException::withMessages([
                                'recordId' => 'These accessories are already allocated to another equipment unit: '.$alreadyAssigned->implode(', ').'.',
                            ]);
                        }
                    })
                    ->after(function (): void {
                        if (LogBatch::isOpen()) {
                            LogBatch::endBatch();
                        }
                    })
                    ->using(function (Model $record, BelongsTo $inverseRelationship, HasMany $relationship): void {
                        DB::transaction(function () use ($record, $inverseRelationship, $relationship): void {
                            $inverseRelationship->associate($relationship->getParent());
                            // Allocated accessories take the parent's location; the observer clears location_id.
                            $record->lifecycle_status_id = LifecycleStatus::Allocated->value;
                            $record->save();

                            $this->createLifecycleLog($record, LifecycleStatus::Allocated->actionId(), LifecycleStatus::Allocated->value, $relationship->getParent()->getKey());
                            AccessoryAllocationLog::allocated($record, $relationship->getParent());
                        });
                    }),
            ])
            ->recordActions([
                DissociateAction::make()
                    ->label('Unallocate')
                    ->using(function (Model $record, Table $table): void {
                        DB::transaction(function () use ($record, $table): void {
                            $this->unallocate($record, $table);

                            $this->createLifecycleLog($record, LifecycleStatus::Idle->actionId(), LifecycleStatus::Idle->value);
                        });
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DissociateBulkAction::make()
                        ->label('Unallocate')
                        ->using(function (
                            DissociateBulkAction $action,
                            EloquentCollection|Collection|LazyCollection $records,
                            Table $table,
                        ): void {
                            DB::transaction(function () use ($action, $records, $table): void {
                                $accessoryIds = [];

                                $records->each(function (Model $record) use ($table, &$accessoryIds): void {
                                    $this->unallocate($record, $table);
                                    $accessoryIds[] = $record->getKey();
                                });

                                if ($accessoryIds !== []) {
                                    $this->createLifecycleLogs($accessoryIds, LifecycleStatus::Idle->actionId(), LifecycleStatus::Idle->value);
                                }

                                $action->reportBulkProcessingSuccessfulRecordsCount(count($accessoryIds));
                            });
                        }),
                ]),
            ])
            ->recordUrl(
                fn (Equipment $record): string => EquipmentResource::withConfiguration(
                    'accessories',
                    fn (): string => EquipmentResource::getUrl('view', ['record' => $record]),
                ),
            );
    }

    /**
     * An unallocated accessory becomes Available (status id idle) and needs a location of its own again,
     * so it stays where its parent equipment is until someone moves it.
     */
    protected function unallocate(Model $record, Table $table): void
    {
        $formerEquipment = $this->getOwnerRecord();

        $record->location_id = $formerEquipment->location_id;
        $record->lifecycle_status_id = LifecycleStatus::Idle->value;

        $table->getInverseRelationshipFor($record)->dissociate();
        $record->save();

        AccessoryAllocationLog::unallocated($record, $formerEquipment);
    }

    protected function createLifecycleLog(
        Model $accessory,
        string $actionId,
        string $statusId,
        ?int $allocateToEquipmentId = null,
    ): void {
        LifecycleLog::query()->create([
            'asset_id' => $accessory->getKey(),
            'action_id' => $actionId,
            'status_id' => $statusId,
            'allocate_to_equipment_id' => $allocateToEquipmentId,
            'performed_by' => Auth::id(),
            'logged_at' => now(),
        ]);
    }

    /**
     * @param  array<int, int|string>  $accessoryIds
     */
    protected function createLifecycleLogs(array $accessoryIds, string $actionId, string $statusId): void
    {
        $loggedAt = now();

        $snapshot = LifecycleLog::withNameSnapshots(['performed_by' => Auth::id()]);

        LifecycleLog::query()->insert(array_map(
            fn (int|string $accessoryId): array => [
                'asset_id' => $accessoryId,
                'action_id' => $actionId,
                'status_id' => $statusId,
                'performed_by' => $snapshot['performed_by'],
                'performed_by_name' => $snapshot['performed_by_name'] ?? null,
                'logged_at' => $loggedAt,
            ],
            $accessoryIds,
        ));
    }
}
