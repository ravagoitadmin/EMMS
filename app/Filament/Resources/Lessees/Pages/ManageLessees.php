<?php

namespace App\Filament\Resources\Lessees\Pages;

use App\Filament\Resources\Lessees\LesseeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageLessees extends ManageRecords
{
    protected static string $resource = LesseeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
