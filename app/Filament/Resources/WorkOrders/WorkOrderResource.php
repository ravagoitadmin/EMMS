<?php

namespace App\Filament\Resources\WorkOrders;

use App\Filament\Concerns\SearchesWorkOrdersGlobally;
use App\Filament\Resources\WorkOrders\Pages\CreateWorkOrder;
use App\Filament\Resources\WorkOrders\Pages\EditWorkOrder;
use App\Filament\Resources\WorkOrders\Pages\ListWorkOrders;
use App\Filament\Resources\WorkOrders\Pages\ViewWorkOrder;
use App\Filament\Resources\WorkOrders\RelationManagers\ArrivalReportsRelationManager;
use App\Filament\Resources\WorkOrders\RelationManagers\InspectionsRelationManager;
use App\Filament\Resources\WorkOrders\RelationManagers\LogsRelationManager;
use App\Filament\Resources\WorkOrders\RelationManagers\LogUpdatesRelationManager;
use App\Filament\Resources\WorkOrders\RelationManagers\NotesRelationManager;
use App\Filament\Resources\WorkOrders\RelationManagers\ReportSubmissionsRelationManager;
use App\Filament\Resources\WorkOrders\Schemas\WorkOrderForm;
use App\Filament\Resources\WorkOrders\Schemas\WorkOrderInfolist;
use App\Filament\Resources\WorkOrders\Tables\WorkOrdersTable;
use App\Models\WorkOrder;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class WorkOrderResource extends Resource
{
    use SearchesWorkOrdersGlobally {
        getGloballySearchableAttributes as workOrderSearchAttributes;
    }

    protected static ?string $model = WorkOrder::class;

    protected static ?string $navigationLabel = 'Work Orders';

    protected static ?string $pluralLabel = 'Work Order';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

    protected static ?string $recordTitleAttribute = 'wo_no';

    protected static ?int $navigationSort = 3;

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with(['equipment', 'department', 'priority', 'status', 'workers', 'createdBy']);

        if (Auth::user()?->hasRole('super_admin')) {
            return $query;
        }

        return $query->where('wo_dep_id', Auth::user()?->user_dep_id);
    }

    public static function getGloballySearchableAttributes(): array
    {
        return [
            ...static::workOrderSearchAttributes(),
            'workers.user_fname',
            'workers.user_lname',
            'wo_problem_found',
            'wo_root_cause',
            'wo_corrective_action',
            'notes.won_note',
            'logs.wol_note',
            'logUpdates.wolu_update_note',
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return WorkOrderForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return WorkOrderInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return WorkOrdersTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            LogUpdatesRelationManager::class,
            NotesRelationManager::class,
            ArrivalReportsRelationManager::class,
            InspectionsRelationManager::class,
            ReportSubmissionsRelationManager::class,
            LogsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWorkOrders::route('/'),
            'create' => CreateWorkOrder::route('/create'),
            'view' => ViewWorkOrder::route('/{record}'),
            'edit' => EditWorkOrder::route('/{record}/edit'),
        ];
    }
}
