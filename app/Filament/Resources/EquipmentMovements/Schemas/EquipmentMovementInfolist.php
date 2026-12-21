<?php

namespace App\Filament\Resources\EquipmentMovements\Schemas;

use App\Filament\Resources\AssetMovements\AssetMovementResource;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Filament\Resources\EquipmentMovements\EquipmentMovementResource;
use App\Models\AssetMovement;
use App\Models\EquipmentMovement;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

/**
 * One time out or time in of a unit, with the trip it belongs to.
 */
class EquipmentMovementInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Movement')
                ->schema([
                    TextEntry::make('moved_at')
                        ->label('Date & Time')
                        ->dateTime('M d, Y h:i A')
                        ->inlineLabel(),
                    TextEntry::make('direction')
                        ->label('Direction')
                        ->badge()
                        ->formatStateUsing(fn (string $state): string => $state === EquipmentMovement::OUT ? 'Out' : 'In')
                        ->color(fn (string $state): string => $state === EquipmentMovement::OUT ? 'warning' : 'success')
                        ->inlineLabel(),
                    TextEntry::make('asset.eqm_prc_code')
                        ->label('Equipment')
                        ->url(fn (EquipmentMovement $record): ?string => self::equipmentUrl($record))
                        ->inlineLabel(),
                    TextEntry::make('asset.eqm_name')
                        ->label('Equipment Name')
                        ->url(fn (EquipmentMovement $record): ?string => self::equipmentUrl($record))
                        ->inlineLabel(),
                    TextEntry::make('asset.assetType.name')
                        ->label('Type')
                        ->placeholder('—')
                        ->inlineLabel(),
                    TextEntry::make('yard.name')
                        ->label('Yard')
                        ->placeholder('—')
                        ->inlineLabel(),
                    TextEntry::make('is_manual')
                        ->label('Recorded By')
                        ->formatStateUsing(fn (bool $state): string => $state ? 'Entered manually' : 'RFID scanner')
                        ->inlineLabel(),
                    TextEntry::make('tag_id')
                        ->label('Tag')
                        ->placeholder('—')
                        ->visible(fn (EquipmentMovement $record): bool => ! $record->is_manual)
                        ->inlineLabel(),
                    TextEntry::make('entered_by')
                        ->label('Entered By')
                        ->state(fn (EquipmentMovement $record): ?string => $record->enteredBy()?->full_name)
                        ->placeholder('—')
                        ->visible(fn (EquipmentMovement $record): bool => $record->is_manual)
                        ->inlineLabel(),
                    TextEntry::make('manual_remarks')
                        ->label('Remarks')
                        ->state(fn (EquipmentMovement $record): ?string => $record->manualRemarks())
                        ->placeholder('—')
                        ->visible(fn (EquipmentMovement $record): bool => $record->is_manual)
                        ->inlineLabel(),
                ]),
            Section::make('Check')
                ->visible(fn (EquipmentMovement $record): bool => EquipmentMovementResource::checkLabel($record) !== null)
                ->schema([
                    TextEntry::make('check')
                        ->label('Check')
                        ->badge()
                        ->state(fn (EquipmentMovement $record): ?string => EquipmentMovementResource::checkLabel($record))
                        ->color(fn (EquipmentMovement $record): string => EquipmentMovementResource::checkColor($record))
                        ->inlineLabel(),
                    TextEntry::make('checked_by')
                        ->label('Checked By')
                        ->state(fn (EquipmentMovement $record): ?string => $record->checkedBy()?->full_name)
                        ->placeholder('—')
                        ->inlineLabel(),
                    TextEntry::make('checked_at')
                        ->label('Checked On')
                        ->state(fn (EquipmentMovement $record): ?string => $record->checkedAt()?->format('M d, Y h:i A'))
                        ->placeholder('—')
                        ->inlineLabel(),
                    TextEntry::make('check_remarks')
                        ->label('Check Remarks')
                        ->state(fn (EquipmentMovement $record): ?string => $record->checkRemarks())
                        ->placeholder('—')
                        ->inlineLabel(),
                ]),
            Section::make('Trip')
                ->description('The trip this movement belongs to. Acknowledge or correct it on the trip.')
                ->schema([
                    TextEntry::make('trip.status')
                        ->label('Trip Status')
                        ->badge()
                        ->state(fn (EquipmentMovement $record): ?string => $record->trip?->status)
                        ->formatStateUsing(fn (string $state): string => AssetMovement::statusLabels()[$state] ?? $state)
                        ->color(fn (string $state): string => match ($state) {
                            AssetMovement::STATUS_ACKNOWLEDGED => 'success',
                            AssetMovement::STATUS_PENDING_ACKNOWLEDGEMENT => 'warning',
                            default => 'danger',
                        })
                        ->url(fn (EquipmentMovement $record): ?string => self::tripUrl($record))
                        ->inlineLabel(),
                    TextEntry::make('trip.time_out')
                        ->label('Time Out')
                        ->dateTime('M d, Y h:i A')
                        ->placeholder('—')
                        ->inlineLabel(),
                    TextEntry::make('trip.time_in')
                        ->label('Time In')
                        ->dateTime('M d, Y h:i A')
                        ->placeholder('Not back yet')
                        ->inlineLabel(),
                    TextEntry::make('trip.duration')
                        ->label('Duration')
                        ->state(fn (EquipmentMovement $record): ?string => $record->trip?->duration)
                        ->placeholder('—')
                        ->inlineLabel(),
                ]),
        ]);
    }

    private static function equipmentUrl(EquipmentMovement $record): ?string
    {
        if ($record->asset === null || ! Auth::user()?->can('view', $record->asset)) {
            return null;
        }

        return EquipmentResource::getUrl('view', ['record' => $record->asset]);
    }

    private static function tripUrl(EquipmentMovement $record): ?string
    {
        if ($record->trip === null || ! Auth::user()?->can('view', $record->trip)) {
            return null;
        }

        return AssetMovementResource::getUrl('view', ['record' => $record->asset_movement_id]);
    }
}
