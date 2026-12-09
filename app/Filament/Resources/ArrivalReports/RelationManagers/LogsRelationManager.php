<?php

namespace App\Filament\Resources\ArrivalReports\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The report's history. Read-only: entries are only ever added by the system.
 */
class LogsRelationManager extends RelationManager
{
    protected static string $relationship = 'logs';

    protected static ?string $title = 'History';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('message')
            ->defaultSort('logged_at', 'desc')
            ->paginated([10, 25, 50])
            ->columns([
                TextColumn::make('logged_at')->label('When')->dateTime('M d, Y h:i A')->sortable(),
                TextColumn::make('department.dep_name')->label('Department')->placeholder('—'),
                TextColumn::make('message')->label('What happened')->wrap(),
                TextColumn::make('user_name')->label('By')->placeholder('System'),
            ]);
    }
}
