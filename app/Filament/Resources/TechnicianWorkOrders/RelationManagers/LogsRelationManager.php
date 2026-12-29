<?php

namespace App\Filament\Resources\TechnicianWorkOrders\RelationManagers;

use App\Filament\Support\WorkOrderFields;
use App\Models\WorkOrder;
use App\Models\WorkOrderLog;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class LogsRelationManager extends RelationManager
{
    protected static string $relationship = 'logs';

    /** The history's stored English words, as the technicians read them. */
    private const TAGALOG_ACTIONS = [
        'create' => 'Ginawa ang work order',
        'as' => 'Nag-assign ng technician',
        'reqcom' => 'Ipinasa ang natapos na trabaho',
        'approve' => 'Inaprubahan',
        'reject' => 'Ibinalik',
        'cancel' => 'Kinansela',
        'upt' => 'In-update',
        'cwo' => 'Tinapos ang work order',
    ];

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return WorkOrderFields::forReader('History Log', 'Kasaysayan');
    }

    protected function getListeners(): array
    {
        return [
            'refreshLogsRelationManager' => '$refresh',
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('wol_id')
                    ->label('Reference No.')
                    ->required()
                    ->maxLength(255),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->poll(WorkOrderFields::REFRESH_EVERY)
            ->recordTitleAttribute('wol_id')
            ->emptyStateHeading(WorkOrderFields::forReader('No history yet', 'Wala pang kasaysayan'))
            ->defaultSort('wol_dt', 'desc')
            ->columns([
                TextColumn::make('wol_a_log')
                    ->label(WorkOrderFields::forReader('Last Action', 'Huling Ginawa'))
                    ->formatStateUsing(fn (string $state, WorkOrderLog $record): string => static::actionLabel($record, $state)),
                TextColumn::make('wol_status_log')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state, WorkOrderLog $record): string => static::statusLabel($record, $state))
                    ->color(fn (WorkOrderLog $record): string => $record->status->status_color)
                    ->icon(fn (WorkOrderLog $record): string => $record->status->status_icon),
                TextColumn::make('by.user_fname')
                    ->label(WorkOrderFields::forReader('By', 'Sino'))
                    ->formatStateUsing(fn ($record) => trim("{$record->by?->user_fname} {$record->by?->user_lname}")),
                TextColumn::make('wol_dt')
                    ->label(WorkOrderFields::forReader('Date & Time', 'Petsa at Oras'))
                    ->dateTime('M d, Y | h:i A'),
            ])
            ->filters([])
            ->headerActions([])
            ->recordActions([
                ViewAction::make()
                    ->label(WorkOrderFields::forReader('View', 'Tingnan'))
                    ->modalHeading(WorkOrderFields::forReader('View History Log', 'Kasaysayan'))
                    ->modalCancelAction(fn (Action $action) => $action->label(WorkOrderFields::forReader('Close', 'Isara'))),
            ])
            ->toolbarActions([]);
    }

    private static function actionLabel(WorkOrderLog $record, string $stored): string
    {
        return WorkOrderFields::forReader($stored, self::TAGALOG_ACTIONS[$record->wol_a_id] ?? $stored);
    }

    /** The status the entry recorded, named for whoever is reading. */
    private static function statusLabel(WorkOrderLog $record, string $stored): string
    {
        return WorkOrderFields::forReader($stored, WorkOrderFields::statusLabel(
            (new WorkOrder)->forceFill(['wo_status_id' => $record->wol_status_id]),
            $stored,
        ));
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        TextEntry::make('wol_a_log')
                            ->label(WorkOrderFields::forReader('Last Action', 'Huling Ginawa'))
                            ->formatStateUsing(fn (string $state, WorkOrderLog $record): string => static::actionLabel($record, $state))
                            ->columnSpanFull(),
                        TextEntry::make('wol_status_log')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(fn (string $state, WorkOrderLog $record): string => static::statusLabel($record, $state))
                            ->color(fn (WorkOrderLog $record): string => $record->status->status_color)
                            ->icon(fn (WorkOrderLog $record): string => $record->status->status_icon),
                        TextEntry::make('wol_note')
                            ->label(WorkOrderFields::forReader('Note', 'Komento'))
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('by.user_fname')
                            ->label(WorkOrderFields::forReader('By', 'Sino'))
                            ->formatStateUsing(fn ($record) => trim("{$record->by?->user_fname} {$record->by?->user_lname}")),
                        TextEntry::make('wol_dt')
                            ->label(WorkOrderFields::forReader('Date & Time', 'Petsa at Oras'))
                            ->dateTime('M d, Y | h:i A'),
                    ]),
            ]);
    }
}
