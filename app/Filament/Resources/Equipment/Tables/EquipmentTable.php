<?php

namespace App\Filament\Resources\Equipment\Tables;

use App\Filament\Resources\Equipment\EquipmentResource;
use App\Filament\Resources\Equipment\Pages\ListEquipment;
use App\Models\AssetType;
use App\Models\Equipment;
use App\Models\Status;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class EquipmentTable
{
    /** @var array<int, string>|null */
    private static ?array $assetTypeOptions = null;

    /**
     * Loaded once per request. SelectColumn resolves its options for every row,
     * so a closure that queries directly would run N queries.
     */
    private static function assetTypeOptions(): array
    {
        return self::$assetTypeOptions ??= AssetType::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * Whether the list shows assets of every status: the All tab (or a page without status tabs). The Deployed,
     * Available, ... tabs show one status each, so they do not need the Status column and filter.
     */
    public static function showsEveryStatus(mixed $livewire): bool
    {
        return ! $livewire instanceof ListEquipment || in_array($livewire->activeTab, [null, '', ListEquipment::ALL_TAB], true);
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->extremePaginationLinks()
            ->poll('30s')
            // The resource query also serves the view/edit pages, which need model, type and brand. The list loads each
            // only while its column is shown.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->without(['equipmentModel', 'type', 'brand']))
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(10)
            ->columns([
                TextColumn::make('eqm_prc_code')
                    ->label('Asset Code')
                    ->toggleable()
                    ->sortable()
                    ->searchable()
                    ->copyable()
                    ->copyMessage('Asset code copied')
                    ->copyMessageDuration(1500)
                    ->disabledClick(),
                TextColumn::make('eqm_name')
                    ->label('Name')
                    ->toggleable()
                    ->sortable()
                    ->searchable(),
                TextColumn::make('equipmentModel.eqmm_name')
                    ->label('Model')
                    ->placeholder('—')
                    ->toggleable()
                    ->sortable()
                    ->searchable(),
                TextColumn::make('eqm_serial_num')
                    ->label('Serial #')
                    ->placeholder('—')
                    ->toggleable()
                    ->sortable()
                    ->searchable(),
                TextColumn::make('assetType.name')
                    ->label('Asset Type')
                    ->badge()
                    ->color(fn ($record): string => $record->isEquipmentAsset() ? 'primary' : 'success')
                    ->icon(fn ($record): Heroicon => $record->isEquipmentAsset() ? Heroicon::OutlinedTruck : Heroicon::OutlinedCog)
                    ->placeholder('—')
                    ->visible(fn (): bool => ! Auth::user()->can('Update:EquipmentResource'))
                    ->toggleable()
                    ->sortable()
                    ->searchable(),
                // SelectColumn::make('asset_type_id')
                //     ->label('Asset Type')
                //     // ->toggleable()
                //     // ->sortable()
                //     // ->searchable()
                //     ->visible(fn(): bool => Auth::user()->can('Update:EquipmentResource'))
                //     ->native(false)
                //     ->options(fn(): array => self::assetTypeOptions())
                //     ->rules(['nullable', 'exists:asset_types,id']),
                // ->afterStateUpdated(function (mixed $state, Set $set): void {
                //     if ((int) $state !== (int) AssetType::accessoryId()) {
                //         $set('parent_id', null);
                //     }
                // }),
                // TextColumn::make('assetType.name')
                //     ->label('Asset Type')
                //     ->badge()
                //     ->toggleable()
                //     ->sortable(),
                TextColumn::make('parent.eqm_name')
                    ->label('Allocated to')
                    ->placeholder('—')
                    ->toggleable()
                    ->searchable()
                    ->visible(
                        fn (): bool => in_array(EquipmentResource::getConfiguration()?->getKey(), ['assets', 'accessories'], true)
                    ),
                TextColumn::make('lifecycleStatus.status_title')
                    ->label('Status')
                    ->toggleable()
                    ->sortable()
                    ->badge()
                    ->icon(fn ($record) => $record->lifecycleStatus?->status_icon)
                    ->color(fn ($record) => $record->lifecycleStatus?->status_color)
                    ->placeholder('—')
                    // A status tab (Deployed, Available, ...) already shows one status, so the column only shows on All.
                    ->visible(fn ($livewire): bool => self::showsEveryStatus($livewire)),
                TextColumn::make('location.name')
                    ->hidden(fn (): bool => ! EquipmentResource::canViewLocation())
                    ->label('Location')
                    // Allocated accessories show their parent equipment's location.
                    ->state(fn ($record): ?string => $record->effectiveLocation()?->full_path)
                    ->description(fn ($record): ?string => $record->isAllocatedAccessory() ? "via {$record->parent?->eqm_name}" : null)
                    ->toggleable()
                    ->searchable()
                    ->sortable(),
                // The rest of the asset's details: off until picked from the columns button.
                TextColumn::make('brand.eqmb_name')
                    ->label('Brand')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('type.eqmt_name')
                    ->label(fn (): string => EquipmentResource::currentAssetTypeCode() === AssetType::ACCESSORY ? 'Accessory Type' : 'Equipment Type')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('eqm_plate_num')
                    ->label('Plate #')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('eqm_chassis_no')
                    ->label('Chassis #')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('year_model')
                    ->label('Year Model')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                TextColumn::make('eqm_date_purchased')
                    ->label('Date Purchased')
                    ->date('M d, Y')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                TextColumn::make('categories.eqmc_name')
                    ->label('Tags')
                    ->badge()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('eqm_next_pm_due_at')
                    ->label('Next PM Due')
                    ->date('M d, Y')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    // Only equipment has a preventive maintenance schedule.
                    ->visible(fn (): bool => in_array(EquipmentResource::currentAssetTypeCode(), [null, AssetType::EQUIPMENT], true)),
            ])
            // ->defaultSort('eqm_name', 'asc')
            ->filters([
                SelectFilter::make('lifecycle_status_id')
                    ->label('Status')
                    ->options(fn (): array => Status::lifecycleOptions())
                    ->visible(fn ($livewire): bool => self::showsEveryStatus($livewire)),
                SelectFilter::make('asset_type_id')
                    ->label('Asset Type')
                    ->relationship('assetType', 'name'),
                // SelectFilter::make('eqm_eqmm_id')
                //     ->label('Model')
                //     ->relationship('equipmentModel', 'eqmm_name')
                //     ->searchable()
                //     ->preload()
                //     ->multiple(),
            ])
            ->recordUrl(
                fn (Model $record): string => EquipmentResource::getUrl('view', ['record' => $record]),
            )
            ->recordActions([
                // ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
