<?php

namespace App\Filament\Resources\ArrivalReports\Pages;

use App\Filament\Resources\ArrivalReports\Actions\CreateArrivalReportAction;
use App\Filament\Resources\ArrivalReports\ArrivalReportResource;
use App\Models\ArrivalReport;
use App\Services\ArrivalReports\ArrivalReportService;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ListArrivalReports extends ListRecords
{
    protected static string $resource = ArrivalReportResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateArrivalReportAction::make()];
    }

    public function getTabs(): array
    {
        $departmentId = app(ArrivalReportService::class)->visibleDepartmentId(Auth::user());

        return [
            'waiting' => Tab::make($departmentId === null ? 'Waiting for a department' : 'Waiting for your department')
                ->badge(fn (): int => ArrivalReport::query()->awaitingDepartment($departmentId)->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->awaitingDepartment($departmentId)),
            'all' => Tab::make('All'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'waiting';
    }
}
