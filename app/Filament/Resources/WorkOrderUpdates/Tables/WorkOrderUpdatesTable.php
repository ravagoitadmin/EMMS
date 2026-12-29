<?php

namespace App\Filament\Resources\WorkOrderUpdates\Tables;

use App\Filament\Resources\Equipment\EquipmentResource;
use App\Filament\Resources\WorkOrderUpdates\WorkOrderUpdateResource;
use App\Filament\Support\WorkOrderFields;
use App\Models\AppUser;
use App\Models\Equipment;
use App\Models\WorkOrderLogUpdate;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class WorkOrderUpdatesTable
{
    /** Characters of a comment shown in the list; the rest is shown when the row is opened. */
    private const COMMENT_LENGTH = 60;

    public static function configure(Table $table): Table
    {
        return $table
            ->poll(WorkOrderFields::REFRESH_EVERY)
            ->defaultSort('wolu_dt', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with([
                'by',
                'workOrder.workers',
                'workOrder.equipment.assetType',
                'workOrder.equipment.location',
                'workOrder.equipment.parent.location',
            ]))
            ->emptyStateHeading(WorkOrderFields::forReader('No work order updates', 'Wala pang update'))
            ->columns([
                TextColumn::make('workOrder.wo_no')
                    ->label('WO #')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('equipment')
                    ->label('Equipment')
                    ->state(fn (WorkOrderLogUpdate $record): ?string => $record->workOrder->equipment?->assetCodeAndName())
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                        'workOrder.equipment',
                        fn (Builder $equipment) => $equipment->where('eqm_name', 'like', "%{$search}%")->orWhere('eqm_prc_code', 'like', "%{$search}%")
                    ))
                    ->wrap()
                    ->placeholder('—'),
                TextColumn::make('technicians')
                    ->label(WorkOrderFields::forReader('Technicians', 'Mga Technician'))
                    ->state(fn (WorkOrderLogUpdate $record): array => $record->workOrder->workers
                        ->map(fn (AppUser $worker): string => "{$worker->user_fname} {$worker->user_lname}")
                        ->all())
                    ->badge()
                    ->listWithLineBreaks()
                    ->placeholder('—'),
                TextColumn::make('wolu_update_note')
                    ->label(WorkOrderFields::forReader('Update Comment', 'Ano ang nagawa'))
                    ->limit(self::COMMENT_LENGTH)
                    ->searchable()
                    ->wrap(),
                TextColumn::make('location')
                    ->label(WorkOrderFields::forReader('Yard / Location', 'Yard / Lugar'))
                    ->state(fn (WorkOrderLogUpdate $record): ?string => $record->workOrder->equipment?->effectiveLocation()?->full_path)
                    ->visible(fn (): bool => EquipmentResource::canViewLocation())
                    ->wrap()
                    ->placeholder('—'),
                TextColumn::make('wolu_dt')
                    ->label(WorkOrderFields::forReader('Date & Time', 'Petsa at Oras'))
                    ->dateTime('M d, Y h:i A')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('equipment')
                    ->label('Equipment')
                    ->options(fn (): array => static::equipmentOptions())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, $equipmentId) => $query->whereHas('workOrder', fn (Builder $workOrder) => $workOrder->where('wo_eqm_id', $equipmentId))
                    )),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label(WorkOrderFields::forReader('View', 'Tingnan'))
                    ->modalWidth(Width::TwoExtraLarge)
                    ->modalHeading(WorkOrderFields::forReader('Work Order Update', 'Update sa Trabaho'))
                    ->modalCancelAction(fn (Action $action) => $action->label(WorkOrderFields::forReader('Close', 'Isara'))),
            ]);
    }

    /**
     * The equipment that has at least one update the user can see.
     *
     * @return array<int, string>
     */
    public static function equipmentOptions(): array
    {
        return Equipment::query()
            ->whereHas('workOrders', fn (Builder $workOrder) => WorkOrderUpdateResource::scopeToReader($workOrder)->whereHas('logUpdates'))
            ->orderBy('eqm_prc_code')
            ->orderBy('eqm_name')
            ->get(['eqm_id', 'eqm_name', 'eqm_prc_code'])
            ->mapWithKeys(fn (Equipment $equipment): array => [$equipment->eqm_id => $equipment->assetCodeAndName()])
            ->all();
    }
}
