<?php

namespace App\Filament\Resources\EquipmentMovements\Pages;

use App\Filament\Resources\EquipmentMovements\EquipmentMovementResource;
use App\Models\EquipmentMovement;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListEquipmentMovements extends ListRecords
{
    protected static string $resource = EquipmentMovementResource::class;

    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All'),
            'for_verification' => Tab::make('For verification')
                ->badge(fn (): int => EquipmentMovement::query()->forVerification()->count())
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->forVerification()),
        ];
    }
}
