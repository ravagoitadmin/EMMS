<?php

namespace App\Filament\Resources\EquipmentMovements\Pages;

use App\Filament\Concerns\HasRecordNavigation;
use App\Filament\Resources\AssetMovements\AssetMovementResource;
use App\Filament\Resources\Equipment\Actions\TripInActions;
use App\Filament\Resources\Equipment\Actions\TripOutActions;
use App\Filament\Resources\EquipmentMovements\EquipmentMovementResource;
use App\Models\EquipmentMovement;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

class ViewEquipmentMovement extends ViewRecord
{
    use HasRecordNavigation;

    protected static string $resource = EquipmentMovementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // On the time out / time in that put the unit in Trip Out / Trip In: Verify or Reject.
            TripOutActions::verify('Verify'),
            TripOutActions::reject('Reject'),
            TripInActions::verify('Verify'),
            TripInActions::reject('Reject'),
            Action::make('viewTrip')
                ->label('View trip')
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->color('gray')
                ->visible(fn (EquipmentMovement $record): bool => $record->trip !== null && (Auth::user()?->can('view', $record->trip) ?? false))
                ->url(fn (EquipmentMovement $record): string => AssetMovementResource::getUrl('view', ['record' => $record->asset_movement_id])),
        ];
    }
}
