<?php

namespace App\Filament\Resources\Equipment\RelationManagers;

use App\Filament\Resources\ArrivalReports\Actions\CreateArrivalReportAction;
use App\Filament\Resources\ArrivalReports\Tables\ArrivalReportsTable;
use App\Models\ArrivalReport;
use App\Models\Equipment;
use App\Services\ArrivalReports\ArrivalReportService;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * The unit's arrival reports, with a button to make a new one. Equipment and service vehicles only (accessories have
 * no trips), for people who may see the reports.
 */
class ArrivalReportsRelationManager extends RelationManager
{
    protected static string $relationship = 'arrivalReports';

    protected static ?string $title = 'Arrival Reports';

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return (string) $ownerRecord->arrivalReports()->sentTo(app(ArrivalReportService::class)->visibleDepartmentId(Auth::user()))->count();
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Equipment
            && $ownerRecord->isMovementTracked()
            && (Auth::user()?->can('viewAny', ArrivalReport::class) ?? false);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return ArrivalReportsTable::configure($table)
            ->headerActions([CreateArrivalReportAction::make($this->getOwnerRecord())]);
    }
}
