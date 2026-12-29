<?php

namespace App\Filament\Resources\MaintenanceInspections;

use App\Filament\Resources\MaintenanceInspections\Pages\AnswerMaintenanceInspection;
use App\Filament\Resources\MaintenanceInspections\Pages\CreateMaintenanceInspection;
use App\Filament\Resources\MaintenanceInspections\Pages\ListMaintenanceInspections;
use App\Filament\Resources\MaintenanceInspections\Pages\ViewMaintenanceInspection;
use App\Filament\Resources\MaintenanceInspections\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\MaintenanceInspections\RelationManagers\LogsRelationManager;
use App\Filament\Resources\MaintenanceInspections\Schemas\MaintenanceInspectionForm;
use App\Filament\Resources\MaintenanceInspections\Schemas\MaintenanceInspectionInfolist;
use App\Filament\Resources\MaintenanceInspections\Tables\MaintenanceInspectionsTable;
use App\Models\MaintenanceInspection;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Maintenance inspections, start to finish in EMS: asset admins ask, managers approve or create and cancel, technicians
 * answer the checklist and verifiers approve it. Every step is a permission ticked in Roles & Permissions. Never edited
 * or deleted by hand.
 */
class MaintenanceInspectionResource extends Resource
{
    protected static ?string $model = MaintenanceInspection::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $navigationLabel = 'Inspections';

    protected static ?string $modelLabel = 'Inspection';

    protected static ?string $pluralModelLabel = 'Inspections';

    protected static ?string $recordTitleAttribute = 'inspection_no';

    protected static ?int $navigationSort = 4;

    /**
     * Super admins see every inspection; everyone else sees the ones they are on or asked for, and (when ticked) their
     * department's.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['equipment'])->visibleTo(auth()->user());
    }

    /** Technicians and verifiers (who only do inspections, never make them) get a short, personal menu entry. */
    private static function isFieldWorker(): bool
    {
        $user = auth()->user();

        return $user !== null
            && ! $user->hasRole('super_admin')
            && ! MaintenanceInspection::allows($user, 'Create')
            && ! MaintenanceInspection::allows($user, 'Approve')
            && (MaintenanceInspection::allows($user, 'Answer') || MaintenanceInspection::allows($user, 'Verify'));
    }

    public static function getNavigationSort(): ?int
    {
        return static::isFieldWorker() ? 1 : static::$navigationSort;
    }

    /** How many inspections are waiting for the person, so they see it without opening the menu. */
    public static function getNavigationBadge(): ?string
    {
        $user = auth()->user();
        $count = $user === null ? 0 : MaintenanceInspection::query()->waitingFor($user)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    /** Managers make an inspection, asset admins and asset managers ask for one. */
    public static function canCreate(): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->can('create', MaintenanceInspection::class) || $user->can('requestInspection', MaintenanceInspection::class));
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['inspection_no', 'equipment_prc_code', 'equipment_name', 'checklist_name', 'department_name', 'technicians', 'requested_by'];
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return static::getEloquentQuery()->latest('requested_at');
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var MaintenanceInspection $record */
        return array_filter([
            'Equipment' => implode(' - ', array_filter([$record->equipment_prc_code, $record->equipment_name])),
            'Checklist' => $record->checklist_name,
            'Status' => MaintenanceInspection::statusLabel($record->status),
            'Date Requested' => $record->requested_at?->format('M d, Y'),
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        return MaintenanceInspectionForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return MaintenanceInspectionInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MaintenanceInspectionsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            ItemsRelationManager::class,
            LogsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMaintenanceInspections::route('/'),
            'create' => CreateMaintenanceInspection::route('/create'),
            'view' => ViewMaintenanceInspection::route('/{record}'),
            'answer' => AnswerMaintenanceInspection::route('/{record}/answer'),
        ];
    }
}
