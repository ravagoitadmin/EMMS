<?php

namespace App\Filament\Resources\ArrivalReports\Pages;

use App\Filament\Resources\ArrivalReports\Actions\CreateArrivalReportAction;
use App\Filament\Resources\ArrivalReports\ArrivalReportResource;
use App\Models\ArrivalReport;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListArrivalReports extends ListRecords
{
    protected static string $resource = ArrivalReportResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateArrivalReportAction::make()];
    }

    public function getTabs(): array
    {
        return [
            'waiting' => Tab::make('Waiting for a department')
                ->badge(fn (): int => ArrivalReport::query()->awaitingAnyDepartment()->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->awaitingAnyDepartment()),
            'all' => Tab::make('All'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'waiting';
    }
}
