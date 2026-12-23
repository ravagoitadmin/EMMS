<?php

namespace App\Filament\Resources\ArrivalReports;

use App\Filament\Resources\ArrivalReports\Pages\ListArrivalReports;
use App\Filament\Resources\ArrivalReports\Pages\ViewArrivalReport;
use App\Filament\Resources\ArrivalReports\RelationManagers\LogsRelationManager;
use App\Filament\Resources\ArrivalReports\Schemas\ArrivalReportInfolist;
use App\Filament\Resources\ArrivalReports\Tables\ArrivalReportsTable;
use App\Models\ArrivalReport;
use App\Services\ArrivalReports\ArrivalReportService;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * The Equipment Arrival Report. Reports are made, and changed before any department answers, from modal forms; each
 * maintenance department answers on the report page. There is no delete: the history stays.
 */
class ArrivalReportResource extends Resource
{
    protected static ?string $model = ArrivalReport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?string $navigationLabel = 'Arrival Reports';

    protected static ?string $modelLabel = 'Arrival Report';

    protected static ?string $pluralModelLabel = 'Arrival Reports';

    protected static ?int $navigationSort = 8;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->sentTo(app(ArrivalReportService::class)->visibleDepartmentId(Auth::user()))
            ->with(['asset', 'responses.department', 'workOrders']);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return ArrivalReportInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ArrivalReportsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [LogsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListArrivalReports::route('/'),
            'view' => ViewArrivalReport::route('/{record}'),
        ];
    }
}
