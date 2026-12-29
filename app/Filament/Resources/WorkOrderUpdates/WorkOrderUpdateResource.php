<?php

namespace App\Filament\Resources\WorkOrderUpdates;

use App\Filament\Resources\WorkOrderUpdates\Pages\ListWorkOrderUpdates;
use App\Filament\Resources\WorkOrderUpdates\Schemas\WorkOrderUpdateInfolist;
use App\Filament\Resources\WorkOrderUpdates\Tables\WorkOrderUpdatesTable;
use App\Models\WorkOrder;
use App\Models\WorkOrderLogUpdate;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Every progress update of the department's work orders in one list, to read only.
 *
 * Access is checked here rather than in a policy: a policy on the update model would also apply to the Update tabs of
 * the work order pages, which technicians read without this permission.
 */
class WorkOrderUpdateResource extends Resource
{
    protected static ?string $model = WorkOrderLogUpdate::class;

    protected static ?string $slug = 'work-order-updates';

    protected static ?string $navigationLabel = 'WO Updates';

    protected static ?string $modelLabel = 'Work Order Update';

    protected static ?string $pluralModelLabel = 'Work Order Updates';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?int $navigationSort = 4;

    public static function canViewAny(): bool
    {
        return Auth::user()?->can('ViewAny:WorkOrderUpdateResource') ?? false;
    }

    public static function getViewAuthorizationResponse(Model $record): Response
    {
        return Auth::user()?->can('View:WorkOrderUpdateResource') ? Response::allow() : Response::deny();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereHas('workOrder', fn (Builder $workOrder) => static::scopeToDepartment($workOrder));
    }

    /**
     * Only the user's own department, except for the super admin.
     *
     * @param  Builder<WorkOrder>  $workOrders
     * @return Builder<WorkOrder>
     */
    public static function scopeToDepartment(Builder $workOrders): Builder
    {
        return Auth::user()?->hasRole('super_admin')
            ? $workOrders
            : $workOrders->where('wo_dep_id', Auth::user()?->user_dep_id);
    }

    public static function table(Table $table): Table
    {
        return WorkOrderUpdatesTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return WorkOrderUpdateInfolist::configure($schema);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWorkOrderUpdates::route('/'),
        ];
    }
}
