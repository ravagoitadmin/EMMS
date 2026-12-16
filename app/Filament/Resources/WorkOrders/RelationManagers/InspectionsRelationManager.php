<?php

namespace App\Filament\Resources\WorkOrders\RelationManagers;

use App\Filament\Resources\Equipment\RelationManagers\MaintenanceInspectionsRelationManager;
use App\Models\WorkOrder;
use Illuminate\Database\Eloquent\Model;

/**
 * The inspections of the work order's unit: the same list, columns and permissions as the unit's own Inspections tab.
 */
class InspectionsRelationManager extends MaintenanceInspectionsRelationManager
{
    protected static string $relationship = 'unitInspections';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof WorkOrder
            && $ownerRecord->equipment !== null
            && parent::canViewForRecord($ownerRecord, $pageClass);
    }
}
