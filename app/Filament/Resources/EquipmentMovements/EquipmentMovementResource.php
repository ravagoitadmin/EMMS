<?php

namespace App\Filament\Resources\EquipmentMovements;

use App\Filament\Resources\Equipment\Actions\TripInActions;
use App\Filament\Resources\Equipment\Actions\TripOutActions;
use App\Filament\Resources\EquipmentMovements\Pages\ListEquipmentMovements;
use App\Filament\Resources\EquipmentMovements\Pages\ViewEquipmentMovement;
use App\Filament\Resources\EquipmentMovements\Schemas\EquipmentMovementInfolist;
use App\Models\AssetType;
use App\Models\EquipmentMovement;
use App\Models\Location;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every time an equipment unit or service vehicle went out or came in, one row each, for the unit (not for each of
 * its RFID tags). Read from the trips; a row opens the movement's details, with a link to its trip (where it is
 * acknowledged or corrected).
 */
class EquipmentMovementResource extends Resource
{
    protected static ?string $model = EquipmentMovement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsUpDown;

    protected static ?string $navigationLabel = 'Equipment Movements';

    protected static ?string $modelLabel = 'Equipment Movement';

    protected static ?string $pluralModelLabel = 'Equipment Movements';

    protected static ?int $navigationSort = 7;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['asset.assetType', 'asset.lifecycleStatus', 'yard', 'trip']);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->extremePaginationLinks()
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('moved_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('moved_at')
                    ->label('Date & Time')
                    ->dateTime('M d, Y h:i A')
                    ->sortable(),
                TextColumn::make('asset.eqm_prc_code')
                    ->label('Equipment')
                    ->description(fn (EquipmentMovement $record): ?string => $record->asset?->eqm_name)
                    ->searchable(['eqm_prc_code', 'eqm_name']),
                TextColumn::make('direction')
                    ->label('Direction')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === EquipmentMovement::OUT ? 'Out' : 'In')
                    ->color(fn (string $state): string => $state === EquipmentMovement::OUT ? 'warning' : 'success'),
                TextColumn::make('yard.name')
                    ->label('Yard')
                    ->placeholder('—'),
                TextColumn::make('is_manual')
                    ->label('Recorded By')
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Entered manually' : 'RFID scanner')
                    ->color(fn (bool $state): ?string => $state ? 'warning' : null),
                TextColumn::make('asset.lifecycleStatus.status_title')
                    ->label('Equipment Status')
                    ->badge()
                    ->color(fn (EquipmentMovement $record): string => $record->asset?->lifecycleStatus?->status_color ?: 'gray')
                    ->placeholder('—'),
                TextColumn::make('asset.assetType.name')
                    ->label('Type')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('direction')
                    ->label('Direction')
                    ->options([EquipmentMovement::OUT => 'Out', EquipmentMovement::IN => 'In']),
                SelectFilter::make('yard_id')
                    ->label('Yard')
                    ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('asset_type')
                    ->label('Type')
                    ->options(fn (): array => AssetType::query()->whereIn('code', [AssetType::EQUIPMENT, AssetType::SERVICE_VEHICLE])->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, $typeId): Builder => $query->whereHas('asset', fn (Builder $asset) => $asset->where('asset_type_id', $typeId)),
                    )),
                Filter::make('moved')
                    ->label('Date')
                    ->schema([
                        DatePicker::make('from'),
                        DatePicker::make('until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->where('moved_at', '>=', $date.' 00:00:00'))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->where('moved_at', '<=', $date.' 23:59:59'))),
            ])
            // On the time out / time in whose unit waits in Trip Out / Trip In: Verify or Reject.
            ->recordActions([
                TripOutActions::verify('Verify')->button(),
                TripOutActions::reject('Reject')->link(),
                TripInActions::verify('Verify')->button(),
                TripInActions::reject('Reject')->link(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return EquipmentMovementInfolist::configure($schema);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEquipmentMovements::route('/'),
            'view' => ViewEquipmentMovement::route('/{record}'),
        ];
    }
}
