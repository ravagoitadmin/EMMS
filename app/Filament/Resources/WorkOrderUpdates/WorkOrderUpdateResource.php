<?php

namespace App\Filament\Resources\WorkOrderUpdates;

use App\Filament\Resources\TechnicianWorkOrders\TechnicianWorkOrderResource;
use App\Filament\Resources\WorkOrderUpdates\Pages\ListWorkOrderUpdates;
use App\Filament\Resources\WorkOrderUpdates\Schemas\WorkOrderUpdateInfolist;
use App\Filament\Resources\WorkOrderUpdates\Tables\WorkOrderUpdatesTable;
use App\Filament\Support\WorkOrderFields;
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
 * Every progress update in one list, to read only: the department's work orders, and for a technician only the work
 * orders they are assigned to.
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

    public static function getBreadcrumb(): string
    {
        return WorkOrderFields::forReader('Work Order Updates', 'Mga Update sa Trabaho');
    }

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
        return parent::getEloquentQuery()->whereHas('workOrder', fn (Builder $workOrder) => static::scopeToReader($workOrder));
    }

    /**
     * The work orders whose updates the user may read: their department's, narrowed to their own for a technician.
     * The super admin reads them all.
     *
     * @param  Builder<WorkOrder>  $workOrders
     * @return Builder<WorkOrder>
     */
    public static function scopeToReader(Builder $workOrders): Builder
    {
        $user = Auth::user();

        if ($user?->hasRole('super_admin')) {
            return $workOrders;
        }

        return $workOrders
            ->where('wo_dep_id', $user?->user_dep_id)
            ->when($user?->hasRole('technician'), fn (Builder $query) => $query
                ->whereNotIn('wo_status_id', TechnicianWorkOrderResource::STATUSES_HIDDEN_FROM_TECHNICIANS)
                ->whereHas('workers', fn (Builder $workers) => $workers->where('user_id', $user->user_id)));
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
