<?php

namespace App\Filament\Resources\InspectionChecklists;

use App\Filament\Resources\InspectionChecklists\Pages\CreateInspectionChecklist;
use App\Filament\Resources\InspectionChecklists\Pages\EditInspectionChecklist;
use App\Filament\Resources\InspectionChecklists\Pages\ListInspectionChecklists;
use App\Filament\Resources\InspectionChecklists\Pages\ViewInspectionChecklist;
use App\Filament\Resources\InspectionChecklists\Schemas\InspectionChecklistForm;
use App\Filament\Resources\InspectionChecklists\Schemas\InspectionChecklistInfolist;
use App\Filament\Resources\InspectionChecklists\Tables\InspectionChecklistsTable;
use App\Jobs\PushChecklistToAppSheet;
use App\Models\Department;
use App\Models\InspectionChecklist;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Checklist templates for maintenance inspections. Kept in EMS and sent to AppSheet after every save; each inspection
 * copies the template's tasks when it is created.
 */
class InspectionChecklistResource extends Resource
{
    protected static ?string $model = InspectionChecklist::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedListBullet;

    protected static ?string $navigationLabel = 'Inspection Checklists';

    protected static ?string $modelLabel = 'Inspection Checklist';

    protected static ?string $pluralModelLabel = 'Inspection Checklists';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 4;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withCount('items')->visibleTo(auth()->user());
    }

    /**
     * @return array<string, string> maintenance department code => name
     */
    public static function departmentOptions(): array
    {
        return Department::query()->where('is_maintenance', true)->orderBy('dep_name')->pluck('dep_name', 'dep_code')->all();
    }

    /** Marks the template as waiting and sends it to AppSheet once the save is committed. */
    public static function sendToAppSheet(InspectionChecklist $checklist): void
    {
        $checklist->forceFill(['push_state' => InspectionChecklist::PUSH_PENDING, 'push_error' => null])->saveQuietly();

        PushChecklistToAppSheet::dispatch($checklist->id)->afterCommit();
    }

    public static function form(Schema $schema): Schema
    {
        return InspectionChecklistForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return InspectionChecklistInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InspectionChecklistsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInspectionChecklists::route('/'),
            'create' => CreateInspectionChecklist::route('/create'),
            'view' => ViewInspectionChecklist::route('/{record}'),
            'edit' => EditInspectionChecklist::route('/{record}/edit'),
        ];
    }
}
