<?php

namespace App\Filament\Resources\WorkOrders\RelationManagers;

use App\Filament\Resources\ArrivalReports\Tables\ArrivalReportsTable;
use App\Filament\Support\WorkOrderFields;
use App\Models\ArrivalReport;
use App\Models\WorkOrder;
use App\Services\ArrivalReports\ArrivalReportService;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * The arrival reports of the work order's unit (equipment and service vehicles; accessories have no trips), for people
 * who may see the reports.
 */
class ArrivalReportsRelationManager extends RelationManager
{
    protected static string $relationship = 'unitArrivalReports';

    protected static ?string $title = 'Arrival Reports';

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return (string) $ownerRecord->unitArrivalReports()->sentTo(app(ArrivalReportService::class)->visibleDepartmentId(Auth::user()))->count();
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof WorkOrder
            && (bool) $ownerRecord->equipment?->isMovementTracked()
            && (Auth::user()?->can('viewAny', ArrivalReport::class) ?? false);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return ArrivalReportsTable::configure($table)->poll(WorkOrderFields::REFRESH_EVERY);
    }
}
