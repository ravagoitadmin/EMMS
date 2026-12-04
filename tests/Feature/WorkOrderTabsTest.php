<?php

namespace Tests\Feature;

use App\Filament\Resources\Equipment\Resources\WorkOrders\WorkOrderResource as EquipmentWorkOrderResource;
use App\Filament\Resources\TechnicianWorkOrders\Pages\ViewTechnicianWorkOrder;
use App\Filament\Resources\TechnicianWorkOrders\TechnicianWorkOrderResource;
use App\Filament\Resources\WorkOrders\WorkOrderResource;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * On every work order screen the History Log tab comes last, after Update, Note and Report.
 */
class WorkOrderTabsTest extends TestCase
{
    public function test_the_history_log_tab_is_last_on_every_work_order_screen(): void
    {
        $screens = [
            'work orders' => WorkOrderResource::getRelations(),
            'equipment work orders' => EquipmentWorkOrderResource::getRelations(),
            'technician work orders' => TechnicianWorkOrderResource::getRelations(),
            'technician work order page' => (new ViewTechnicianWorkOrder)->getRelationManagers(),
        ];

        foreach ($screens as $screen => $relationManagers) {
            $this->assertSame('LogsRelationManager', Str::afterLast(end($relationManagers), '\\'), "History Log is not last on {$screen}.");
        }
    }
}
